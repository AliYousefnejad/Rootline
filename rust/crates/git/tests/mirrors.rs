//! Runs against real repositories made with the git binary.
use rootline_git::{Credential, GitError, Mirrors};
use std::io::{BufRead, BufReader, Write};
use std::net::TcpListener;
use std::path::{Path, PathBuf};
use std::process::Command;
use std::sync::{Arc, Mutex};
use tempfile::TempDir;

struct Fixture {
    dir: TempDir,
    mirrors: Mirrors,
}

impl Fixture {
    fn new(format: &str) -> Self {
        let dir = TempDir::new().unwrap();
        let mirrors = Mirrors::new(dir.path().join("mirrors")).allow_local();
        let fixture = Self { dir, mirrors };
        std::fs::create_dir(fixture.repo()).unwrap();
        fixture.git(&[
            "init",
            "-q",
            "-b",
            "main",
            &format!("--object-format={format}"),
        ]);
        fixture
    }

    fn repo(&self) -> PathBuf {
        self.dir.path().join("repo")
    }

    fn url(&self) -> String {
        self.repo().to_str().unwrap().to_owned()
    }

    fn git(&self, args: &[&str]) -> String {
        self.git_at(args, 1_700_000_000)
    }

    fn git_at(&self, args: &[&str], seconds: u32) -> String {
        let output = Command::new("git")
            .args(args)
            .current_dir(self.repo())
            .env("GIT_CONFIG_GLOBAL", "/dev/null")
            .env("GIT_CONFIG_NOSYSTEM", "1")
            .env("GIT_AUTHOR_NAME", "Ada | Lovelace")
            .env("GIT_AUTHOR_EMAIL", "ada@example.com")
            .env("GIT_AUTHOR_DATE", format!("{seconds} +0200"))
            .env("GIT_COMMITTER_NAME", "Bot")
            .env("GIT_COMMITTER_EMAIL", "bot@example.com")
            .env("GIT_COMMITTER_DATE", format!("{seconds} +0200"))
            .output()
            .unwrap();
        assert!(
            output.status.success(),
            "{args:?}: {}",
            String::from_utf8_lossy(&output.stderr)
        );
        String::from_utf8(output.stdout).unwrap().trim().to_owned()
    }

    fn commit(&self, path: &str, content: &[u8], subject: &str, seconds: u32) -> String {
        let file = self.repo().join(path);
        std::fs::create_dir_all(file.parent().unwrap()).unwrap();
        std::fs::write(file, content).unwrap();
        self.git(&["add", "-A"]);
        self.git_at(&["commit", "-q", "-m", subject], seconds);
        self.git(&["rev-parse", "HEAD"])
    }

    async fn sync(&self) {
        self.mirrors.sync("shop", &self.url(), None).await.unwrap();
    }

    async fn resolve(&self, rev: &str) -> Option<String> {
        self.mirrors.resolve("shop", rev).await.unwrap()
    }
}

async fn reads_code(format: &str, sha_len: usize) {
    let f = Fixture::new(format);
    let first = f.commit(
        "app/Foo.php",
        b"one\ntwo\nthree\n",
        "Add: a | \"b\"",
        1_700_000_000,
    );
    let other = f.commit("README.md", b"hi\n", "Docs", 1_700_000_100);
    let last = f.commit(
        "app/Foo.php",
        b"one\n2\nthree\n",
        "Change two",
        1_700_000_200,
    );
    f.git(&["tag", "-a", "v1.0", "-m", "release", &first]);
    f.git(&["branch", "feature/x", &other]);
    f.sync().await;
    assert_eq!(first.len(), sha_len);

    for (rev, expected) in [
        (last.clone(), Some(&last)),
        (last[..8].to_owned(), Some(&last)),
        (last.to_uppercase(), Some(&last)),
        ("main".into(), Some(&last)),
        ("feature/x".into(), Some(&other)),
        ("v1.0".into(), Some(&first)),
        (format!("shop@{first}"), Some(&first)),
        (format!("app-{}", &first[..10]), Some(&first)),
        ("nope".into(), None),
        ("HEAD".into(), None),
        ("0".repeat(40), None),
        ("0".repeat(64), None),
        ("shop@1.2.3".into(), None),
    ] {
        assert_eq!(f.resolve(&rev).await.as_ref(), expected, "{rev}");
    }

    let m = &f.mirrors;
    let path = m
        .find_path("shop", &last, "/var/www/html/releases/7/app/Foo.php")
        .await
        .unwrap();
    assert_eq!(path.as_deref(), Some("app/Foo.php"));

    let lines = m.lines("shop", &first, "app/Foo.php", 2, 1).await.unwrap();
    let lines: Vec<_> = lines.iter().map(|l| (l.number, l.text.as_str())).collect();
    assert_eq!(lines, [(1, "one"), (2, "two"), (3, "three")]);
    assert_eq!(
        m.lines("shop", &last, "app/Foo.php", 2, 0).await.unwrap()[0].text,
        "2"
    );
    for (path, line) in [("app/Foo.php", 4), ("missing", 1), ("app", 1)] {
        assert!(
            m.lines("shop", &last, path, line, 1)
                .await
                .unwrap()
                .is_empty(),
            "{path}"
        );
    }

    let commits = m
        .recent_commits("shop", &last, "app/Foo.php", 10)
        .await
        .unwrap();
    assert_eq!(commits.len(), 2);
    assert_eq!((&commits[0].sha, &commits[1].sha), (&last, &first));
    assert_eq!(commits[1].subject, "Add: a | \"b\"");
    assert_eq!(commits[1].author, "Ada | Lovelace");
    assert_eq!(commits[1].date.timestamp(), 1_700_000_000);
    assert_eq!(
        m.recent_commits("shop", &last, "app/Foo.php", 1)
            .await
            .unwrap()
            .len(),
        1
    );
    assert_eq!(
        m.recent_commits("shop", &first, "app/Foo.php", 9)
            .await
            .unwrap()
            .len(),
        1
    );
    assert!(
        m.recent_commits("shop", &last, "missing", 9)
            .await
            .unwrap()
            .is_empty()
    );

    assert_eq!(m.contains("shop", &last, &first).await.unwrap(), Some(true));
    assert_eq!(
        m.contains("shop", &first, &last).await.unwrap(),
        Some(false)
    );
    let unknown = "1".repeat(sha_len);
    assert_eq!(m.contains("shop", &last, &unknown).await.unwrap(), None);
    assert_eq!(m.contains("shop", &unknown, &last).await.unwrap(), None);
}

#[tokio::test]
async fn reads_sha1_repository() {
    reads_code("sha1", 40).await;
}

#[tokio::test]
async fn reads_sha256_repository() {
    reads_code("sha256", 64).await;
}

#[tokio::test]
async fn unusual_files() {
    let f = Fixture::new("sha1");
    std::os::unix::fs::symlink("/etc/passwd", f.repo().join("link")).unwrap();
    std::fs::write(f.repo().join("b*.txt"), "star\n").unwrap();
    std::fs::write(f.repo().join("bin"), b"\x7fELF\0\0").unwrap();
    std::fs::write(f.repo().join("big"), "0123456789\n".repeat(600_000)).unwrap();
    let sha = f.commit("bcd.txt", b"plain\n", "Files", 1_700_000_000);
    let blob = f.git(&["rev-parse", "HEAD:bcd.txt"]);
    f.sync().await;

    let lines = async |path, line| f.mirrors.lines("shop", &sha, path, line, 0).await.unwrap();
    assert_eq!(lines("b*.txt", 1).await[0].text, "star");
    assert_eq!(lines("big", 100).await[0].text, "0123456789");
    assert!(
        lines("big", 599_999).await.is_empty(),
        "past the size limit"
    );
    assert!(lines("bin", 1).await.is_empty());
    assert!(lines("link", 1).await.is_empty());
    assert_eq!(
        f.mirrors
            .find_path("shop", &sha, "/srv/link")
            .await
            .unwrap(),
        None
    );
    // An object id that is not a commit is unknown, not a failure.
    assert_eq!(f.resolve(&blob).await, None);
    assert_eq!(f.resolve(&blob[..12]).await, None);
}

#[tokio::test]
async fn updates_and_prunes() {
    let f = Fixture::new("sha1");
    let first = f.commit("a", b"1\n", "One", 1_700_000_000);
    f.git(&["branch", "old"]);
    f.sync().await;
    assert_eq!(f.resolve("old").await, Some(first.clone()));

    let second = f.commit("a", b"2\n", "Two", 1_700_000_100);
    f.git(&["branch", "-D", "old"]);
    f.git(&["tag", "v2"]);
    assert_eq!(f.resolve("main").await, Some(first));
    f.sync().await;
    assert_eq!(f.resolve("main").await, Some(second.clone()));
    assert_eq!(f.resolve("v2").await, Some(second.clone()));
    assert_eq!(f.resolve("old").await, None);

    // A moved repository keeps its mirror and gets the new URL.
    let moved = f.dir.path().join("moved");
    std::fs::rename(f.repo(), &moved).unwrap();
    assert!(f.mirrors.sync("shop", &f.url(), None).await.is_err());
    let url = format!("file://{}", moved.display());
    f.mirrors.sync("shop", &url, None).await.unwrap();
    let config = f.dir.path().join("mirrors/shop.git/config");
    assert!(std::fs::read_to_string(config).unwrap().contains(&url));
    assert_eq!(f.resolve("main").await, Some(second));
}

#[tokio::test]
async fn parallel_syncs() {
    let f = Fixture::new("sha1");
    let sha = f.commit("a", b"1\n", "One", 1_700_000_000);
    let url = f.url();
    let sync = || f.mirrors.sync("shop", &url, None);
    let (a, b, c, d) = tokio::join!(sync(), sync(), sync(), sync());
    for result in [a, b, c, d] {
        result.unwrap();
    }
    assert_eq!(f.resolve("main").await, Some(sha));
    assert_no_temp(&f.dir.path().join("mirrors"));
}

#[tokio::test]
async fn recovers_from_killed_git() {
    let f = Fixture::new("sha1");
    f.commit("a", b"1\n", "One", 1_700_000_000);
    f.sync().await;
    let sha = f.commit("a", b"2\n", "Two", 1_700_000_100);
    let lock = f.dir.path().join("mirrors/shop.git/refs/heads/main.lock");
    std::fs::create_dir_all(lock.parent().unwrap()).unwrap();
    let file = std::fs::File::create(&lock).unwrap();
    // A fresh lock may belong to a running git, so it is left alone.
    assert!(f.mirrors.sync("shop", &f.url(), None).await.is_err());
    let old = std::time::SystemTime::now() - std::time::Duration::from_secs(3600);
    file.set_modified(old).unwrap();
    f.sync().await;
    assert_eq!(f.resolve("main").await, Some(sha));
}

#[tokio::test]
async fn failed_clone_leaves_nothing() {
    let f = Fixture::new("sha1");
    let missing = f.dir.path().join("missing");
    let result = f
        .mirrors
        .sync("shop", missing.to_str().unwrap(), None)
        .await;
    assert!(matches!(result, Err(GitError::Failed(_))), "{result:?}");
    assert!(!f.dir.path().join("mirrors/shop.git").exists());
    assert_no_temp(&f.dir.path().join("mirrors"));
    assert!(matches!(
        f.mirrors.resolve("shop", "main").await,
        Err(GitError::Failed(_))
    ));
}

#[tokio::test]
async fn rejects_unsafe_input() {
    let f = Fixture::new("sha1");
    let sha = f.commit("a", b"1\n", "One", 1_700_000_000);
    f.sync().await;
    let m = &f.mirrors;
    fn invalid<T: std::fmt::Debug>(result: rootline_git::Result<T>) {
        assert!(matches!(result, Err(GitError::Invalid(_))), "{result:?}");
    }
    let strict = Mirrors::new(f.dir.path().join("strict"));
    invalid(strict.sync("shop", &f.url(), None).await);
    invalid(m.sync("../x", &f.url(), None).await);
    invalid(m.sync("shop", "ext::sh -c id", None).await);
    for rev in ["--all", "main..x", "main@{0}", "main:a", "main^"] {
        invalid(m.resolve("shop", rev).await);
    }
    for path in ["../a", "/a", "-a", "a\0b"] {
        invalid(m.lines("shop", &sha, path, 1, 1).await);
        invalid(m.recent_commits("shop", &sha, path, 1).await);
    }
    for bad in ["main", &sha[..10], "--output=x"] {
        invalid(m.lines("shop", bad, "a", 1, 1).await);
        invalid(m.find_path("shop", bad, "a").await);
        invalid(m.recent_commits("shop", bad, "a", 1).await);
        invalid(m.contains("shop", bad, &sha).await);
        invalid(m.contains("shop", &sha, bad).await);
    }
}

const TOKEN: &str = "s3cr3t'$(id)\"tok en";

/// A server that gives `reply` to every request and records what it was sent.
fn serve(reply: String) -> (String, Arc<Mutex<Vec<String>>>) {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    let origin = format!("http://{}", listener.local_addr().unwrap());
    let requests = Arc::new(Mutex::new(Vec::new()));
    let seen = Arc::clone(&requests);
    std::thread::spawn(move || {
        for stream in listener.incoming() {
            let mut stream = stream.unwrap();
            let mut request = String::new();
            for line in BufReader::new(&stream).lines() {
                match line {
                    Ok(line) if !line.is_empty() => request += &(line + "\n"),
                    _ => break,
                }
            }
            let authorized = request.contains("Authorization:");
            seen.lock().unwrap().push(request);
            let head = if authorized {
                reply.as_str()
            } else {
                "401 Unauthorized\r\nWWW-Authenticate: Basic realm=\"x\""
            };
            let _ = write!(
                stream,
                "HTTP/1.1 {head}\r\nContent-Type: text/plain\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{TOKEN}",
                TOKEN.len()
            );
        }
    });
    (origin, requests)
}

fn credential() -> Credential {
    Credential {
        username: "reader".into(),
        token: TOKEN.into(),
    }
}

#[tokio::test]
async fn token_is_sent_but_never_shown() {
    let f = Fixture::new("sha1");
    // The server also echoes the token in its error message.
    let (origin, requests) = serve("403 Forbidden".into());
    let error = f
        .mirrors
        .sync("shop", &format!("{origin}/r"), Some(&credential()))
        .await
        .unwrap_err();
    assert!(
        requests
            .lock()
            .unwrap()
            .iter()
            .any(|r| r.contains("Authorization: Basic"))
    );
    assert!(matches!(error, GitError::Failed(_)), "{error:?}");
    assert!(!format!("{error} {error:?} {:?}", credential()).contains("s3cr3t"));

    let (origin, requests) = serve("403 Forbidden".into());
    f.mirrors
        .sync("shop", &format!("{origin}/r"), None)
        .await
        .unwrap_err();
    assert!(
        !requests
            .lock()
            .unwrap()
            .iter()
            .any(|r| r.contains("Authorization"))
    );
}

#[tokio::test]
async fn token_stays_with_its_origin() {
    let f = Fixture::new("sha1");
    let (other, other_requests) = serve("403 Forbidden".into());
    let redirect = format!("302 Found\r\nLocation: {other}/r/info/refs?service=git-upload-pack");
    let (origin, requests) = serve(redirect);
    f.mirrors
        .sync("shop", &format!("{origin}/r"), Some(&credential()))
        .await
        .unwrap_err();
    assert!(
        requests
            .lock()
            .unwrap()
            .iter()
            .any(|r| r.contains("Authorization: Basic"))
    );
    let other_requests = other_requests.lock().unwrap();
    assert!(!other_requests.is_empty(), "the redirect was not followed");
    assert!(!other_requests.iter().any(|r| r.contains("Authorization")));
}

#[tokio::test]
async fn credential_must_be_printable() {
    let f = Fixture::new("sha1");
    for token in ["", "a\nb"] {
        let credential = Credential {
            username: "u".into(),
            token: token.into(),
        };
        let result = f
            .mirrors
            .sync("shop", "https://example.invalid/r", Some(&credential))
            .await;
        assert!(matches!(result, Err(GitError::Invalid(_))), "{result:?}");
    }
}

fn assert_no_temp(root: &Path) {
    for entry in std::fs::read_dir(root).unwrap() {
        let name = entry.unwrap().file_name().into_string().unwrap();
        assert!(!name.starts_with(".tmp-"), "{name}");
    }
}
