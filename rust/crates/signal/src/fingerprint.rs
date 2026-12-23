//! Groups occurrences of the same bug under one stable hash.
use crate::{Signal, suspect_frame};
use regex::Regex;
use sha2::{Digest, Sha256};
use std::{borrow::Cow, sync::LazyLock};

/// The patterns are constants covered by the tests, so a bad one cannot reach production.
fn regex(pattern: &str) -> Regex {
    Regex::new(pattern).expect("static regex")
}

/// Everything up to and including a release directory: `/var/www/releases/20260101120000/`.
/// The directory must look like a number, version or SHA; `app/releases/notes/` is ordinary code.
static RELEASE_DIR: LazyLock<Regex> =
    LazyLock::new(|| regex(r"(?:[^\s:{}]*/)?\breleases/(?:v?[0-9][\w.-]*|[0-9a-f]{7,40})/"));

/// Line numbers in generated names: `{closure:App\Jobs\Sync::handle():42}`.
static LINE_SUFFIX: LazyLock<Regex> = LazyLock::new(|| regex(r":[0-9]+"));

/// Parts of a message that differ per occurrence: quoted values, UUIDs, hex ids, numbers.
/// `\B` before a single quote skips apostrophes, as in `can't`.
static VARIABLE: LazyLock<Regex> = LazyLock::new(|| {
    regex(
        r#"(?xi)
        "[^"]*" | \B'[^']*' | `[^`]*`
        | \b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b
        | \b0x[0-9a-f]+\b | \b[0-9a-f]{7,}\b
        | [0-9]+"#,
    )
});

/// Same bug, same fingerprint: hash of exception type and top application frame (file, function).
/// Without a frame, the title with its variable parts removed takes the frame's place.
#[must_use]
pub fn fingerprint(signal: &Signal) -> String {
    // A type with spaces is not a class name but text taken from a title, so it may hold ids.
    let kind = if signal.exception_type.contains(char::is_whitespace) {
        VARIABLE.replace_all(&signal.exception_type, "?")
    } else {
        Cow::Borrowed(signal.exception_type.as_str())
    };

    match suspect_frame(signal) {
        Some(frame) => {
            let function = strip_deploy(frame.function.as_deref().unwrap_or_default());
            let function = LINE_SUFFIX.replace_all(&function, "");
            hash(&["frame", &kind, &strip_deploy(&frame.file), &function])
        }
        None => hash(&["title", &kind, &VARIABLE.replace_all(&signal.title, "?")]),
    }
}

/// Removes the parts of a path that change with every deploy.
fn strip_deploy(path: &str) -> String {
    let path = path.replace('\\', "/");
    RELEASE_DIR.replace_all(&path, "").into_owned()
}

/// Hashes the length before each part, so ("ab", "c") and ("a", "bc") give different results.
fn hash(parts: &[&str]) -> String {
    let mut hasher = Sha256::new();
    for part in parts {
        hasher.update((part.len() as u64).to_be_bytes());
        hasher.update(part.as_bytes());
    }
    hex::encode(hasher.finalize())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::Frame;
    use chrono::DateTime;

    fn signal(kind: &str, title: &str, frames: Vec<Frame>) -> Signal {
        Signal {
            external_id: "1".into(),
            environment: "production".into(),
            release: None,
            exception_type: kind.into(),
            title: title.into(),
            frames,
            occurred_at: DateTime::UNIX_EPOCH,
            url: None,
        }
    }

    fn at(file: &str, function: &str, line: u32) -> String {
        let frame = Frame {
            file: file.into(),
            function: Some(function.into()),
            line: Some(line),
            in_app: true,
        };
        fingerprint(&signal("E", "title", vec![frame]))
    }

    fn untraced(kind: &str, title: &str) -> String {
        fingerprint(&signal(kind, title, vec![]))
    }

    #[test]
    fn is_sha256_hex() {
        let print = at("a.php", "run", 1);
        assert_eq!(print.len(), 64);
        assert!(print.bytes().all(|b| b.is_ascii_hexdigit()));
    }

    #[test]
    fn ignores_line_numbers_and_release_dirs() {
        let expected = at("app/Order.php", "total", 10);
        for path in [
            "app/Order.php",
            "/var/www/releases/20260101120000/app/Order.php",
            "/srv/releases/57/app/Order.php",
            "/srv/releases/v1.4.0/app/Order.php",
            "/srv/releases/3f2a9c1b7d/app/Order.php",
        ] {
            assert_eq!(at(path, "total", 99), expected, "{path}");
        }
        assert_ne!(
            at("app/releases/notes/a.php", "f", 1),
            at("app/releases/drafts/a.php", "f", 1)
        );
    }

    #[test]
    fn ignores_line_numbers_in_closure_names() {
        assert_eq!(
            at("a.php", r"{closure:App\Sync::handle():42}", 42),
            at("a.php", r"{closure:App\Sync::handle():57}", 57)
        );
        assert_eq!(
            at("a.php", "{closure:/srv/releases/1/routes/web.php:3}", 3),
            at("a.php", "{closure:/srv/releases/2/routes/web.php:8}", 8)
        );
        assert_ne!(
            at("a.php", r"{closure:App\Sync::handle():42}", 42),
            at("a.php", r"{closure:App\Sync::failed():42}", 42)
        );
    }

    #[test]
    fn separates_type_file_and_function() {
        assert_ne!(at("ab", "c", 1), at("a", "bc", 1));
        assert_ne!(at("a.php", "f", 1), at("b.php", "f", 1));
        assert_ne!(untraced("ab", "c"), untraced("a", "bc"));
    }

    #[test]
    fn without_frames_uses_the_normalised_title() {
        let expected = untraced("message", "Order 1 of 'bob' failed: 3f2a9c1b");
        assert_eq!(
            untraced("message", "Order 977 of 'al' failed: deadbeef01"),
            expected
        );
        assert_ne!(
            untraced("message", "Invoice 1 of 'bob' failed: 1"),
            expected
        );
        assert_ne!(
            untraced("message", "can't read, won't stop"),
            untraced("message", "can't write, won't stop")
        );
        assert_eq!(
            untraced("Timeout after 30s", "Timeout after 30s: x"),
            untraced("Timeout after 45s", "Timeout after 45s: x")
        );
    }
}
