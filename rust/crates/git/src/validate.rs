//! Checks for every value that comes from outside before it reaches git.
use crate::{GitError, Result};

/// Mirror key, used as a folder name.
pub fn key(key: &str) -> Result<()> {
    let safe = |b: u8| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'_' || b == b'-';
    if key.is_empty() || key.len() > 100 || !key.bytes().all(safe) {
        return Err(GitError::Invalid("key must be 1-100 of a-z, 0-9, _ and -"));
    }
    Ok(())
}

/// 7 to 64 hex characters: an abbreviated or full object id.
pub fn is_hex(value: &str) -> bool {
    (7..=64).contains(&value.len()) && value.bytes().all(|b| b.is_ascii_hexdigit())
}

/// A full SHA-1 or SHA-256 commit id.
pub fn full_sha(sha: &str) -> Result<()> {
    if matches!(sha.len(), 40 | 64) && is_hex(sha) {
        Ok(())
    } else {
        Err(GitError::Invalid("commit must be a full 40 or 64 hex SHA"))
    }
}

/// A commit id, tag, branch or release name. Excludes all git revision syntax.
pub fn rev(rev: &str) -> Result<()> {
    let safe = |b: u8| b.is_ascii_alphanumeric() || b"._/@+-".contains(&b);
    if rev.is_empty()
        || rev.len() > 250
        || !rev.bytes().all(safe)
        || rev.starts_with('-')
        || rev.contains("..")
    {
        return Err(GitError::Invalid("unsafe revision name"));
    }
    Ok(())
}

/// A file path relative to the repository root.
pub fn path(path: &str) -> Result<()> {
    if path.is_empty()
        || path.len() > 4096
        || path.starts_with(['-', ':'])
        || path.contains('\0')
        || path.split('/').any(|part| matches!(part, "" | "." | ".."))
    {
        return Err(GitError::Invalid(
            "path must be relative and inside the repository",
        ));
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn keys() {
        for ok in ["a", "shop_api-2"] {
            assert!(key(ok).is_ok(), "{ok}");
        }
        for bad in ["", "A", "a/b", "..", "a.b", "a b", "é", &"a".repeat(101)] {
            assert!(key(bad).is_err(), "{bad}");
        }
    }

    #[test]
    fn revs() {
        for ok in [
            "main",
            "v1.2.3",
            "feature/x",
            "pkg@1.0.0+build",
            "app-abcdef1",
        ] {
            assert!(rev(ok).is_ok(), "{ok}");
        }
        for bad in [
            "", "-x", "--all", "a..b", "a@{1}", "a:b", "a^", "a~1", "a b", "a\0b", "a\nb", "*",
        ] {
            assert!(rev(bad).is_err(), "{bad:?}");
        }
    }

    #[test]
    fn shas() {
        assert!(full_sha(&"a".repeat(40)).is_ok());
        assert!(full_sha(&"a".repeat(64)).is_ok());
        for bad in ["", "abcdef1", "HEAD", &"g".repeat(40), &"a".repeat(41)] {
            assert!(full_sha(bad).is_err(), "{bad}");
        }
    }

    #[test]
    fn paths() {
        for ok in ["a.rs", "src/a b.rs", "app/[id]/page.tsx", "ü/*.txt"] {
            assert!(path(ok).is_ok(), "{ok}");
        }
        for bad in [
            "",
            "/etc/passwd",
            "../a",
            "a/../b",
            "a//b",
            "a/",
            "-a",
            "a\0",
            ":(glob)x",
        ] {
            assert!(path(bad).is_err(), "{bad:?}");
        }
    }
}
