//! Masks secrets and personal data in free text such as error titles.
//!
//! When in doubt this masks too much rather than too little: a less readable title is a smaller
//! problem than a stored password.
use regex::{Captures, Regex};
use std::sync::LazyLock;

const MASKED: &str = "[masked]";

/// The patterns are constants covered by the tests, so a bad one cannot reach production.
fn regex(pattern: &str) -> Regex {
    Regex::new(pattern).expect("static regex")
}

/// `scheme://user:pass@host`, also `scheme://token@host`.
static URL_CREDENTIALS: LazyLock<Regex> =
    LazyLock::new(|| regex(r"(?i)\b([a-z][a-z0-9+.-]*://)[^\s/?#]+@"));

/// `password=x`, `DB_PASSWORD: "x y"`, `'token' => 'x'`, `Authorization: Bearer x`, JSON.
/// The separator must follow the key directly, so `TokenMismatchException: ...` is left alone,
/// and the value cannot start with `:` or `=`, so `Token::parse` and `token == x` are too.
static KEY_VALUE: LazyLock<Regex> = LazyLock::new(|| {
    regex(
        r#"(?xis)
        (
            (?: password | passwd | pwd | secret | token | authorization
              | (?:api|access|private)[_-]?key )
            \\?["']? \s* (?: => | [:=] ) \s*
        )
        (?: (?:bearer|basic|digest|token) \s+ )?
        (?:
            \[masked\]                          # already masked, keep what follows
          | \\" [^"]* (?:"|$)                   # quoted inside an escaped JSON string
          | "  (?: [^"\\] | \\. )* (?:"|\\?$)   # a cut-off title may lack the closing quote
          | '  (?: [^'\\] | \\. )* (?:'|\\?$)
          | [^\s&:=>] [^\s&]*
        )"#,
    )
});

static AUTH_SCHEME: LazyLock<Regex> =
    LazyLock::new(|| regex(r"(?i)\b(bearer|basic)\s+([a-z0-9._~+/=-]{8,})"));

static JWT: LazyLock<Regex> = LazyLock::new(|| regex(r"\beyJ[\w-]{5,}\.[\w-]{5,}(?:\.[\w-]*)?"));

/// The last part must be letters, so `lodash@4.17.21` is not an email. `%40` is a URL-encoded `@`.
static EMAIL: LazyLock<Regex> =
    LazyLock::new(|| regex(r"[\w.+'-]+(?:@|%40)(?:[\w-]+\.)+\p{L}{2,}\b"));

/// At least 13 digits, optionally grouped by single spaces or dashes.
static DIGIT_RUN: LazyLock<Regex> = LazyLock::new(|| regex(r"[0-9](?:[ -]?[0-9]){12,}"));

static IPV4: LazyLock<Regex> = LazyLock::new(|| {
    regex(
        r"\b(?:(?:25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\.){3}(?:25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\b",
    )
});

/// Replaces secrets and personal data in `text` by `[masked]`.
#[must_use]
pub fn mask(text: &str) -> String {
    let text = URL_CREDENTIALS.replace_all(text, "${1}[masked]@");
    let text = KEY_VALUE.replace_all(&text, "${1}[masked]");
    let text = AUTH_SCHEME.replace_all(&text, |c: &Captures| {
        if looks_like_token(&c[2]) {
            format!("{} {MASKED}", &c[1])
        } else {
            c[0].to_string()
        }
    });
    let text = JWT.replace_all(&text, MASKED);
    let text = EMAIL.replace_all(&text, MASKED);
    let text = DIGIT_RUN.replace_all(&text, |c: &Captures| {
        if contains_card(&c[0]) {
            MASKED.to_string()
        } else {
            c[0].to_string()
        }
    });
    IPV4.replace_all(&text, MASKED).into_owned()
}

/// Tells `Basic dXNlcjpwYXNz` from ordinary words, as in `Basic authentication failed`.
fn looks_like_token(word: &str) -> bool {
    word.len() >= 20
        || word.contains(|c: char| c.is_ascii_digit() || c == '=')
        || word.chars().skip(1).any(|c| c.is_ascii_uppercase())
}

/// Tries every sequence of whole groups, because a number may stand right before the card:
/// `order 12 4111 1111 1111 1111`.
fn contains_card(run: &str) -> bool {
    let groups: Vec<&str> = run.split([' ', '-']).collect();
    (0..groups.len()).any(|start| {
        let mut digits = String::new();
        for group in &groups[start..] {
            digits.push_str(group);
            if digits.len() > 19 {
                return false;
            }
            if digits.len() >= 13 && passes_luhn(&digits) {
                return true;
            }
        }
        false
    })
}

/// The checksum used by payment cards. Filters out most other long numbers.
fn passes_luhn(digits: &str) -> bool {
    let sum: u32 = digits
        .bytes()
        .rev()
        .enumerate()
        .map(|(i, byte)| {
            let digit = u32::from(byte - b'0');
            match (i % 2, digit) {
                (0, d) => d,
                (_, d) if d > 4 => d * 2 - 9,
                (_, d) => d * 2,
            }
        })
        .sum();
    sum.is_multiple_of(10)
}

#[cfg(test)]
mod tests {
    use super::mask;

    #[test]
    fn masks_secrets_and_personal_data() {
        for (input, expected) in [
            (
                "no user jane.doe+x@mail.example.com found",
                "no user [masked] found",
            ),
            ("GET /?email=jane%40example.com", "GET /?email=[masked]"),
            (
                "sent Bearer abc123def456 twice",
                "sent Bearer [masked] twice",
            ),
            ("Basic dXNlcjpwYXNz rejected", "Basic [masked] rejected"),
            ("Authorization: Bearer abc.def", "Authorization: [masked]"),
            ("bad eyJhbGciOi.eyJzdWIiOiIx.c2lnbmF0dXJl!", "bad [masked]!"),
            ("password=hunter2 for bob", "password=[masked] for bob"),
            (
                "DB_PASSWORD: \"two words\" set",
                "DB_PASSWORD: [masked] set",
            ),
            (r#"{"token":"a\"b","id":1}"#, r#"{"token":[masked],"id":1}"#),
            (
                r#"{\"secret\":\"a b\",\"id\":1}"#,
                r#"{\"secret\":[masked],\"id\":1}"#,
            ),
            ("['api_key' => 'abc']", "['api_key' => [masked]]"),
            ("password=\"cut off here", "password=[masked]"),
            (
                "/cb?access_token=abc&page=2",
                "/cb?access_token=[masked]&page=2",
            ),
            (
                "postgres://app:p@ss@db.example.com/x",
                "postgres://[masked]@db.example.com/x",
            ),
            (
                "card 4111 1111 1111 1111 declined",
                "card [masked] declined",
            ),
            ("order 12 4111-1111-1111-1111", "order [masked]"),
            ("connect 192.168.1.20:5432", "connect [masked]:5432"),
        ] {
            assert_eq!(mask(input), expected);
            assert_eq!(mask(expected), expected, "masking twice changes nothing");
        }
    }

    #[test]
    fn keeps_ordinary_error_text() {
        for text in [
            "Illuminate\\Session\\TokenMismatchException: CSRF token mismatch.",
            "App\\Models\\Order::total() on null in Order.php:142",
            "Token::parse failed, token == null",
            "Basic authentication failed",
            "Unexpected token < in JSON at position 0",
            "release 3f2a9c1b7d4e5f60718293a4b5c6d7e8f9012345",
            "job 4111111111111112 took 1234567890 ms",
            "lodash@4.17.21 needs PHP 8.4.1",
            "https://example.com:8080/users/42?page=2",
        ] {
            assert_eq!(mask(text), text);
        }
    }
}
