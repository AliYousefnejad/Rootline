//! The plain text shown in chat channels.

use crate::Message;

const ELLIPSIS: char = '…';
const MAX_NAME: usize = 100;
const MAX_LOCATION: usize = 300;
const SHORT_SHA: usize = 10;

/// Builds the message in at most `limit` UTF-16 units, with the link last.
/// The title is what gets cut, so the link always survives.
pub(crate) fn compose(message: &Message, limit: usize) -> String {
    let short = |value: &str, max| truncate(&one_line(value), max);

    let event = match message.reason.as_str() {
        "new" => "New error",
        "regression" => "Regression",
        _ => "Error update",
    };
    let mut headline = format!("{event} in {}", short(&message.project, MAX_NAME));
    let environment = short(&message.environment, MAX_NAME);
    if !environment.is_empty() {
        headline.push_str(&format!(" ({environment})"));
    }

    let mut details = Vec::new();
    if let Some(location) = &message.location {
        details.push(short(location, MAX_LOCATION));
    }
    if let Some(commit) = message.commit.as_deref().map(str::trim)
        && !commit.is_empty()
    {
        let sha: String = commit.chars().take(SHORT_SHA).collect();
        details.push(format!("Commit {sha}"));
    }
    details.push(message.url.trim().to_owned());
    details.retain(|line| !line.is_empty());
    let details = details.join("\n");

    // Two line breaks surround the title.
    let used = units(&headline) + units(&details) + 2;
    let title = short(&message.title, limit.saturating_sub(used));
    [headline, title, details]
        .into_iter()
        .filter(|part| !part.is_empty())
        .collect::<Vec<_>>()
        .join("\n")
}

/// Joins all whitespace, so untrusted text cannot add lines of its own.
pub(crate) fn one_line(text: &str) -> String {
    text.split_whitespace().collect::<Vec<_>>().join(" ")
}

/// Cuts to `max` UTF-16 units, ellipsis included, never inside a character.
pub(crate) fn truncate(text: &str, max: usize) -> String {
    if units(text) <= max {
        return text.to_owned();
    }
    let Some(mut room) = max.checked_sub(ELLIPSIS.len_utf16()) else {
        return String::new();
    };
    let mut cut: String = text
        .chars()
        .take_while(|c| match room.checked_sub(c.len_utf16()) {
            Some(left) => {
                room = left;
                true
            }
            None => false,
        })
        .collect();
    cut.push(ELLIPSIS);
    cut
}

fn units(text: &str) -> usize {
    text.encode_utf16().count()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn message() -> Message {
        Message {
            reason: "new".into(),
            project: "shop".into(),
            environment: "production".into(),
            title: "TypeError: x is undefined".into(),
            location: Some("src/cart.ts:42".into()),
            commit: Some("0123456789abcdef".into()),
            url: "https://rootline.test/i/1".into(),
        }
    }

    #[test]
    fn full_message() {
        assert_eq!(
            compose(&message(), 4096),
            "New error in shop (production)\nTypeError: x is undefined\nsrc/cart.ts:42\n\
             Commit 0123456789\nhttps://rootline.test/i/1"
        );
    }

    #[test]
    fn headline_follows_the_reason() {
        let headline = |reason: &str| {
            let message = Message {
                reason: reason.into(),
                ..message()
            };
            compose(&message, 4096).lines().next().map(str::to_owned)
        };
        assert_eq!(
            headline("regression").as_deref(),
            Some("Regression in shop (production)")
        );
        assert_eq!(
            headline("spike").as_deref(),
            Some("Error update in shop (production)")
        );
    }

    #[test]
    fn missing_details_leave_no_empty_lines() {
        let message = Message {
            environment: String::new(),
            location: None,
            commit: Some(" ".into()),
            title: "a\n\nb".into(),
            ..message()
        };
        assert_eq!(
            compose(&message, 4096),
            "New error in shop\na b\nhttps://rootline.test/i/1"
        );
    }

    #[test]
    fn emoji_title_is_cut_and_link_survives() {
        for padding in ["", "x"] {
            let message = Message {
                title: format!("{padding}{}", "🔥".repeat(5000)),
                location: Some("é/".repeat(5000)),
                project: "p".repeat(5000),
                ..message()
            };
            let text = compose(&message, 4096);
            assert!((4095..=4096).contains(&units(&text)), "{}", units(&text));
            assert!(text.ends_with("\nhttps://rootline.test/i/1"));
            assert!(text.contains("🔥…\n"));
        }
    }

    #[test]
    fn truncate_edges() {
        assert_eq!(truncate("abc", 3), "abc");
        assert_eq!(truncate("abcd", 3), "ab…");
        assert_eq!(truncate("🔥🔥", 3), "🔥…");
        assert_eq!(truncate("🔥🔥", 2), "…");
        assert_eq!(truncate("abc", 0), "");
    }
}
