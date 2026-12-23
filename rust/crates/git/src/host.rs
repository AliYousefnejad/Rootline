//! Web links for known git hosts.
use crate::remote::{Remote, Scheme};
use crate::{GitHost, validate};
use std::fmt::Write;

impl GitHost {
    /// Reads `github`, `gitlab` or `plain`, ignoring case.
    pub fn parse(name: &str) -> Option<Self> {
        match name.trim().to_ascii_lowercase().as_str() {
            "github" => Some(Self::Github),
            "gitlab" => Some(Self::Gitlab),
            "plain" => Some(Self::Plain),
            _ => None,
        }
    }

    /// Web page of a commit. None for `Plain` and for input that is not a safe link.
    pub fn commit_url(self, repo_url: &str, sha: &str) -> Option<String> {
        self.object_url(repo_url, "commit", sha)
    }

    /// Web page of a file at a commit, scrolled to `line`.
    pub fn line_url(self, repo_url: &str, sha: &str, path: &str, line: u32) -> Option<String> {
        validate::path(path).ok()?;
        let blob = self.object_url(repo_url, "blob", sha)?;
        Some(format!("{blob}/{}#L{}", encode(path, ""), line.max(1)))
    }

    fn object_url(self, repo_url: &str, kind: &str, sha: &str) -> Option<String> {
        let separator = match self {
            Self::Github => "",
            Self::Gitlab => "/-",
            Self::Plain => return None,
        };
        if !validate::is_hex(sha) {
            return None;
        }
        Some(format!("{}{separator}/{kind}/{sha}", web_base(repo_url)?))
    }
}

/// Repository home page, from any URL form git accepts.
fn web_base(repo_url: &str) -> Option<String> {
    let remote = Remote::parse(repo_url.trim()).ok()?;
    let origin = match remote.scheme {
        Scheme::Https | Scheme::Http => remote.origin(),
        // The SSH port says nothing about the web server, so it is dropped.
        Scheme::Ssh => format!(
            "https://{}",
            match remote.host {
                // SSH-over-443 endpoints of the public hosts.
                "ssh.github.com" => "github.com",
                "altssh.gitlab.com" => "gitlab.com",
                host => host,
            }
        ),
    };
    let path = remote.path.trim_end_matches('/');
    let path = path
        .strip_suffix(".git")
        .unwrap_or(path)
        .trim_end_matches('/');
    if path.is_empty() || path.split('/').any(|part| matches!(part, "" | "." | "..")) {
        return None;
    }
    // A URL path may already be percent-encoded, so `%` is kept here.
    Some(format!("{origin}/{}", encode(path, "%")))
}

/// Percent-encodes everything except unreserved characters, `/` and `keep`.
fn encode(path: &str, keep: &str) -> String {
    let mut out = String::with_capacity(path.len());
    for byte in path.bytes() {
        if byte.is_ascii_alphanumeric()
            || b"-._~/".contains(&byte)
            || keep.as_bytes().contains(&byte)
        {
            out.push(char::from(byte));
        } else {
            // Writing to a String cannot fail.
            let _ = write!(out, "%{byte:02X}");
        }
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    const SHA: &str = "0123456789abcdef0123456789abcdef01234567";

    #[test]
    fn parses_names() {
        assert_eq!(GitHost::parse("GitHub"), Some(GitHost::Github));
        assert_eq!(GitHost::parse("gitlab"), Some(GitHost::Gitlab));
        assert_eq!(GitHost::parse("plain"), Some(GitHost::Plain));
        assert_eq!(GitHost::parse("svn"), None);
    }

    #[test]
    fn commit_links() {
        for (host, repo, base) in [
            (
                GitHost::Github,
                "https://github.com/o/r.git",
                "https://github.com/o/r",
            ),
            (
                GitHost::Github,
                "git@github.com:o/r.git",
                "https://github.com/o/r",
            ),
            (
                GitHost::Github,
                "ssh://git@ssh.github.com:443/o/r.git",
                "https://github.com/o/r",
            ),
            (
                GitHost::Gitlab,
                "ssh://git@git.acme.io:2222/a/b/r.git/",
                "https://git.acme.io/a/b/r/-",
            ),
            (
                GitHost::Gitlab,
                "git@git.acme.io:a/b/r",
                "https://git.acme.io/a/b/r/-",
            ),
            (
                GitHost::Gitlab,
                "https://git.acme.io:8443/a/r",
                "https://git.acme.io:8443/a/r/-",
            ),
            (
                GitHost::Gitlab,
                "http://localhost:8080/a/r.git",
                "http://localhost:8080/a/r/-",
            ),
        ] {
            assert_eq!(
                host.commit_url(repo, SHA),
                Some(format!("{base}/commit/{SHA}")),
                "{repo}"
            );
        }
    }

    #[test]
    fn line_links() {
        assert_eq!(
            GitHost::Github.line_url("git@github.com:o/r.git", SHA, "app/[id]/a b#1.ts", 7),
            Some(format!(
                "https://github.com/o/r/blob/{SHA}/app/%5Bid%5D/a%20b%231.ts#L7"
            ))
        );
        assert_eq!(
            GitHost::Gitlab.line_url("https://gitlab.com/g/s/r.git", SHA, "src/ü.php", 12),
            Some(format!(
                "https://gitlab.com/g/s/r/-/blob/{SHA}/src/%C3%BC.php#L12"
            ))
        );
    }

    #[test]
    fn no_links() {
        assert_eq!(
            GitHost::Plain.commit_url("https://github.com/o/r", SHA),
            None
        );
        assert_eq!(
            GitHost::Plain.line_url("https://github.com/o/r", SHA, "a", 1),
            None
        );
        for repo in [
            "javascript:alert(1)",
            "https://u:secret@github.com/o/r",
            "/srv/r",
            "",
        ] {
            assert_eq!(GitHost::Github.commit_url(repo, SHA), None, "{repo}");
        }
        assert_eq!(
            GitHost::Github.commit_url("https://github.com/o/r", "main"),
            None
        );
        assert_eq!(
            GitHost::Github.line_url("https://github.com/o/r", SHA, "../a", 1),
            None
        );
    }
}
