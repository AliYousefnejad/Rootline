//! Mirror clones on disk and the questions Rootline asks about them.
use crate::command::{Git, NETWORK_TIMEOUT};
use crate::{CodeLine, Commit, Credential, GitError, Mirrors, Result, remote, validate};
use chrono::DateTime;
use std::fs::{File, TryLockError};
use std::io::ErrorKind;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant, SystemTime};
use tokio::fs;

/// Room for the file list of a very large repository.
const TREE_LIMIT: u64 = 128 * 1024 * 1024;
const MAX_CONTEXT: u32 = 500;
const MAX_COMMITS: u32 = 1000;
const MAX_LINE_CHARS: usize = 500;
/// Longer than any git command may run, so what is older has no owner.
const STALE: Duration = Duration::from_secs(15 * 60);
const TEMP_PREFIX: &str = ".tmp-";

impl Mirrors {
    pub fn new(root: impl Into<PathBuf>) -> Self {
        Self {
            root: root.into(),
            allow_local: false,
        }
    }

    /// Also accepts `file://` URLs and absolute paths. For tests and development.
    pub fn allow_local(self) -> Self {
        Self {
            allow_local: true,
            ..self
        }
    }

    /// Clones the repository, or fetches changes if the mirror exists.
    pub async fn sync(&self, key: &str, url: &str, credential: Option<&Credential>) -> Result<()> {
        let repo = self.path(key)?;
        let access = remote::check(url, self.allow_local)?;
        let root = std::path::absolute(&self.root)?;
        fs::create_dir_all(&root).await?;
        let _lock = lock(&root.join(format!("{key}.lock"))).await?;

        if fs::try_exists(&repo).await? {
            remove_stale_locks(&repo).await?;
            tracing::debug!(key, "fetching mirror");
            // The URL is stored only after it worked.
            Git::in_repo(&repo)
                .network(&access, credential)?
                .args([
                    "fetch",
                    "--quiet",
                    "--prune",
                    "--no-tags",
                    "--no-write-fetch-head",
                ])
                .args([
                    "--no-auto-maintenance",
                    "--end-of-options",
                    url,
                    "+refs/*:refs/*",
                ])
                .success()
                .await?;
            Git::in_repo(&repo)
                .args(["config", "remote.origin.url", url])
                .success()
                .await?;
            let maintenance = Git::in_repo(&repo)
                .timeout(NETWORK_TIMEOUT)
                .args(["maintenance", "run", "--auto", "--quiet"])
                .success()
                .await;
            if let Err(error) = maintenance {
                tracing::warn!(key, %error, "mirror maintenance failed");
            }
            return Ok(());
        }

        remove_stale_clones(&root).await?;
        tracing::debug!(key, "cloning mirror");
        static NEXT: AtomicU64 = AtomicU64::new(0);
        let id = NEXT.fetch_add(1, Ordering::Relaxed);
        let temp = root.join(format!("{TEMP_PREFIX}{key}-{}-{id}", std::process::id()));
        let cloned = Git::new(&root)
            .network(&access, credential)?
            .args(["clone", "--quiet", "--mirror", "--no-local", "--template="])
            .args(["--end-of-options", url])
            .args([&temp])
            .success()
            .await;
        let result = match cloned {
            Ok(_) => fs::rename(&temp, &repo).await.map_err(GitError::from),
            Err(error) => Err(error),
        };
        if result.is_err() {
            // The first error matters more; a leftover is removed by a later clone.
            let _ = fs::remove_dir_all(&temp).await;
        }
        result
    }

    /// Full commit SHA of a commit id, tag, branch or release name, None if unknown.
    /// For releases such as `package@<sha>` and `app-<sha>` the trailing SHA is used.
    pub async fn resolve(&self, key: &str, rev: &str) -> Result<Option<String>> {
        validate::rev(rev)?;
        let repo = self.existing(key).await?;
        if validate::is_hex(rev)
            && let Some(sha) = commit(&repo, rev).await?
        {
            return Ok(Some(sha));
        }
        for kind in ["tags", "heads"] {
            if let Some(sha) = commit(&repo, &format!("refs/{kind}/{rev}")).await? {
                return Ok(Some(sha));
            }
        }
        match trailing_hex(rev) {
            Some(hex) => commit(&repo, hex).await,
            None => Ok(None),
        }
    }

    /// The tracked file that best matches a path from a stack trace, which often
    /// starts with a deploy folder. None if nothing matches or the match is ambiguous.
    pub async fn find_path(&self, key: &str, sha: &str, reported: &str) -> Result<Option<String>> {
        validate::full_sha(sha)?;
        let repo = self.existing(key).await?;
        let tree = Git::in_repo(&repo)
            .limit(TREE_LIMIT)
            .args([
                "ls-tree",
                "-r",
                "-z",
                "--full-tree",
                "--end-of-options",
                sha,
            ])
            .success()
            .await?;
        let files = tree
            .split(|b| *b == 0)
            .filter_map(parse_file)
            .map(|(_, path)| path);
        Ok(best_match(files, reported).map(str::to_owned))
    }

    /// The code around `line`. Empty if the file is missing or binary, or the line
    /// is out of range.
    pub async fn lines(
        &self,
        key: &str,
        sha: &str,
        path: &str,
        line: u32,
        context: u32,
    ) -> Result<Vec<CodeLine>> {
        validate::full_sha(sha)?;
        validate::path(path)?;
        let repo = self.existing(key).await?;
        let entry = Git::in_repo(&repo)
            .args([
                "ls-tree",
                "-z",
                "--full-tree",
                "--end-of-options",
                sha,
                "--",
                path,
            ])
            .success()
            .await?;
        let Some((blob, _)) = entry.split(|b| *b == 0).find_map(parse_file) else {
            return Ok(Vec::new());
        };
        let output = Git::in_repo(&repo)
            .args(["cat-file", "--end-of-options", "blob", blob])
            .output()
            .await?;
        if !output.truncated && output.code != Some(0) {
            return Err(output.into_error());
        }
        Ok(cut_lines(&output.stdout, output.truncated, line, context))
    }

    /// Commits that changed `path`, newest first, starting at `sha`.
    pub async fn recent_commits(
        &self,
        key: &str,
        sha: &str,
        path: &str,
        limit: u32,
    ) -> Result<Vec<Commit>> {
        validate::full_sha(sha)?;
        validate::path(path)?;
        let repo = self.existing(key).await?;
        let limit = format!("--max-count={}", limit.min(MAX_COMMITS));
        let log = Git::in_repo(&repo)
            .args([
                "log",
                "-z",
                "--no-color",
                "--format=%H%x00%ct%x00%an%x00%s",
                &limit,
            ])
            .args(["--end-of-options", sha, "--", path])
            .success()
            .await?;
        parse_log(&log)
    }

    /// Whether the commit `fix` is part of `sha`. None if either is unknown.
    pub async fn contains(&self, key: &str, sha: &str, fix: &str) -> Result<Option<bool>> {
        validate::full_sha(sha)?;
        validate::full_sha(fix)?;
        let repo = self.existing(key).await?;
        for id in [sha, fix] {
            if commit(&repo, id).await?.is_none() {
                return Ok(None);
            }
        }
        let output = Git::in_repo(&repo)
            .args(["merge-base", "--is-ancestor", "--end-of-options", fix, sha])
            .output()
            .await?;
        match output.code {
            Some(0) => Ok(Some(true)),
            Some(1) => Ok(Some(false)),
            _ => Err(output.into_error()),
        }
    }

    fn path(&self, key: &str) -> Result<PathBuf> {
        validate::key(key)?;
        Ok(std::path::absolute(&self.root)?.join(format!("{key}.git")))
    }

    async fn existing(&self, key: &str) -> Result<PathBuf> {
        let repo = self.path(key)?;
        if fs::try_exists(repo.join("HEAD")).await? {
            Ok(repo)
        } else {
            Err(GitError::Failed(
                "the repository has not been synced yet".into(),
            ))
        }
    }
}

/// Resolves an already validated name to a commit.
async fn commit(repo: &Path, name: &str) -> Result<Option<String>> {
    let output = Git::in_repo(repo)
        .args(["rev-parse", "--verify", "--quiet", "--end-of-options"])
        .args([format!("{name}^{{commit}}")])
        .output()
        .await?;
    match output.code {
        Some(0) => {
            let sha = String::from_utf8_lossy(&output.stdout).trim().to_owned();
            validate::full_sha(&sha)
                .map_err(|_| GitError::Failed("unexpected rev-parse output".into()))?;
            Ok(Some(sha))
        }
        Some(1) => Ok(None),
        _ => Err(output.into_error()),
    }
}

/// The SHA at the end of a release name, if a separator comes before it.
fn trailing_hex(rev: &str) -> Option<&str> {
    let at = rev.rfind(|c: char| !c.is_ascii_hexdigit())?;
    let hex = &rev[at + 1..];
    (!rev.as_bytes()[at].is_ascii_alphanumeric() && validate::is_hex(hex)).then_some(hex)
}

/// Object id and path of an `ls-tree` record. None for folders, links and submodules,
/// and for paths the other methods would reject.
fn parse_file(record: &[u8]) -> Option<(&str, &str)> {
    let (info, path) = std::str::from_utf8(record).ok()?.split_once('\t')?;
    let mut info = info.split(' ');
    let is_file = info.next()?.starts_with("100") && info.next()? == "blob";
    (is_file && validate::path(path).is_ok()).then_some((info.next()?, path))
}

fn best_match<'a>(files: impl Iterator<Item = &'a str>, reported: &str) -> Option<&'a str> {
    let reported = reported.replace('\\', "/");
    // Drops schemes such as `file://`, `app:///` and `webpack:///`.
    let reported = reported
        .split_once("://")
        .map_or(reported.as_str(), |(_, path)| path);
    // What comes before `..` is unknown, so only the part after it counts.
    let mut wanted: Vec<&str> = reported
        .rsplit('/')
        .take_while(|part| *part != "..")
        .filter(|part| !matches!(*part, "" | "."))
        .collect();
    let exact = wanted.iter().rev().copied().collect::<Vec<_>>().join("/");
    wanted.truncate(256);

    // (matching parts, whole tracked path matched)
    let mut best = (0, false);
    let mut found = None;
    for file in files {
        if file == exact {
            return Some(file);
        }
        let parts = file
            .rsplit('/')
            .zip(&wanted)
            .take_while(|(a, b)| a == *b)
            .count();
        // A tracked path that is fully inside the reported one beats a partial match of
        // the same length. A bare file name is too weak for that and must be unique.
        let score = (parts, parts > 1 && parts == file.split('/').count());
        if parts > 0 && score > best {
            best = score;
            found = Some(file);
        } else if score == best {
            found = None;
        }
    }
    found
}

fn cut_lines(data: &[u8], truncated: bool, line: u32, context: u32) -> Vec<CodeLine> {
    // The same test git uses to call a file binary.
    if line == 0 || data.iter().take(8000).any(|b| *b == 0) {
        return Vec::new();
    }
    let mut lines: Vec<&[u8]> = data.split(|b| *b == b'\n').collect();
    // Empty after the final newline, or cut in the middle of a line.
    if truncated || lines.last().is_some_and(|last| last.is_empty()) {
        lines.pop();
    }
    if line as usize > lines.len() {
        return Vec::new();
    }
    let context = context.min(MAX_CONTEXT);
    let first = line.saturating_sub(context).max(1);
    (first..=line.saturating_add(context))
        .zip(&lines[first as usize - 1..])
        .map(|(number, text)| {
            let mut text =
                String::from_utf8_lossy(text.strip_suffix(b"\r").unwrap_or(text)).into_owned();
            if let Some((end, _)) = text.char_indices().nth(MAX_LINE_CHARS) {
                text.truncate(end);
            }
            CodeLine { number, text }
        })
        .collect()
}

/// Reads NUL separated fields. Git does not allow NUL inside any of them.
fn parse_log(log: &[u8]) -> Result<Vec<Commit>> {
    let unexpected = || GitError::Failed("unexpected log output".into());
    let text = String::from_utf8_lossy(log);
    let Some(text) = text.strip_suffix('\0') else {
        return if text.is_empty() {
            Ok(Vec::new())
        } else {
            Err(unexpected())
        };
    };
    let fields: Vec<&str> = text.split('\0').collect();
    fields
        .chunks(4)
        .map(|record| {
            let [sha, seconds, author, subject] = record else {
                return Err(unexpected());
            };
            let seconds = seconds.parse().map_err(|_| unexpected())?;
            Ok(Commit {
                sha: (*sha).to_owned(),
                author: (*author).to_owned(),
                date: DateTime::from_timestamp(seconds, 0).ok_or_else(unexpected)?,
                subject: (*subject).to_owned(),
            })
        })
        .collect()
}

/// Waits for the lock of one mirror. It covers this process and others on the
/// machine, and the system releases it when its owner exits.
async fn lock(path: &Path) -> Result<File> {
    let file = File::options()
        .create(true)
        .truncate(false)
        .write(true)
        .open(path)?;
    let start = Instant::now();
    loop {
        match file.try_lock() {
            Ok(()) => return Ok(file),
            Err(TryLockError::WouldBlock) if start.elapsed() < NETWORK_TIMEOUT => {
                tokio::time::sleep(Duration::from_millis(100)).await;
            }
            Err(TryLockError::WouldBlock) => return Err(GitError::Timeout),
            Err(TryLockError::Error(error)) => return Err(error.into()),
        }
    }
}

async fn is_stale(path: &Path) -> Result<bool> {
    match fs::symlink_metadata(path).await {
        Ok(meta) => Ok(SystemTime::now()
            .duration_since(meta.modified()?)
            .is_ok_and(|age| age > STALE)),
        Err(error) if error.kind() == ErrorKind::NotFound => Ok(false),
        Err(error) => Err(error.into()),
    }
}

/// Removes clones that were interrupted, for example by a restart.
async fn remove_stale_clones(root: &Path) -> Result<()> {
    let mut entries = fs::read_dir(root).await?;
    while let Some(entry) = entries.next_entry().await? {
        let is_temp = entry.file_name().to_string_lossy().starts_with(TEMP_PREFIX);
        if is_temp && is_stale(&entry.path()).await? {
            // Another process may remove it at the same time.
            let _ = fs::remove_dir_all(entry.path()).await;
        }
    }
    Ok(())
}

/// A killed git leaves `*.lock` files that would make every later fetch fail.
async fn remove_stale_locks(repo: &Path) -> Result<()> {
    let mut locks: Vec<PathBuf> = [
        "packed-refs.lock",
        "config.lock",
        "HEAD.lock",
        "objects/maintenance.lock",
    ]
    .map(|name| repo.join(name))
    .into();
    let mut folders = vec![repo.join("refs")];
    while let Some(folder) = folders.pop() {
        let mut entries = fs::read_dir(folder).await?;
        while let Some(entry) = entries.next_entry().await? {
            if entry.file_type().await?.is_dir() {
                folders.push(entry.path());
            } else if entry.path().extension().is_some_and(|ext| ext == "lock") {
                locks.push(entry.path());
            }
        }
    }
    for path in locks {
        if is_stale(&path).await? {
            tracing::warn!(path = %path.display(), "removing stale git lock");
            let _ = fs::remove_file(path).await;
        }
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn release_suffix() {
        assert_eq!(trailing_hex("shop@abcdef1"), Some("abcdef1"));
        assert_eq!(trailing_hex("app-1.2-abcdef12"), Some("abcdef12"));
        assert_eq!(trailing_hex("shop@abc"), None);
        assert_eq!(trailing_hex("releaseabcdef1"), None);
        assert_eq!(trailing_hex("abcdef1"), None);
    }

    #[test]
    fn path_matching() {
        let files = [
            "app/Foo.php",
            "legacy/app/Foo.php",
            "index.php",
            "admin/index.php",
            "src/a/util.js",
            "src/b/util.js",
            "lib/only.rb",
        ];
        let find = |reported| best_match(files.into_iter(), reported);
        for (reported, expected) in [
            (
                "/var/www/html/releases/2026/app/Foo.php",
                Some("app/Foo.php"),
            ),
            ("/srv/legacy/app/Foo.php", Some("legacy/app/Foo.php")),
            ("C:\\sites\\shop\\app\\Foo.php", Some("app/Foo.php")),
            ("webpack:///./src/a/util.js", Some("src/a/util.js")),
            ("../../src/b/util.js", Some("src/b/util.js")),
            ("app:///other/only.rb", Some("lib/only.rb")),
            ("index.php", Some("index.php")),
            // Only the file name matches and it is not unique.
            ("/var/www/index.php", None),
            ("/x/util.js", None),
            ("/x/missing.js", None),
            ("Foo.php/", None),
            ("", None),
            ("/", None),
        ] {
            assert_eq!(find(reported), expected, "{reported}");
        }
    }

    #[test]
    fn line_cutting() {
        let numbers = |lines: Vec<CodeLine>| lines.iter().map(|l| l.number).collect::<Vec<_>>();
        let data = b"one\r\ntwo\nthree\nfour\n";
        assert_eq!(numbers(cut_lines(data, false, 1, 1)), [1, 2]);
        assert_eq!(numbers(cut_lines(data, false, 4, 1)), [3, 4]);
        assert_eq!(numbers(cut_lines(data, false, 2, u32::MAX)), [1, 2, 3, 4]);
        assert_eq!(numbers(cut_lines(data, true, 3, 0)), [3]);
        assert_eq!(cut_lines(data, false, 1, 0)[0].text, "one");
        for line in [0, 5, u32::MAX] {
            assert!(cut_lines(data, false, line, 2).is_empty(), "{line}");
        }
        assert!(cut_lines(b"", false, 1, 2).is_empty());
        assert!(cut_lines(b"a\0b\n", false, 1, 2).is_empty());
        assert_eq!(cut_lines(b"caf\xe9", false, 1, 0)[0].text, "caf\u{fffd}");
        let long = cut_lines("é".repeat(900).as_bytes(), false, 1, 0);
        assert_eq!(long[0].text, "é".repeat(500));
    }
}
