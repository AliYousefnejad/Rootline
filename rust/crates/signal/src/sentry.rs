//! Sentry webhooks: issue alerts (`event_alert`) and errors (`error`).
//!
//! Only the event ID is required. Every other field is read leniently, because SDKs differ in what
//! they send and an incomplete error report is still worth more than a rejected one.
use crate::{Connector, Frame, Signal, SignalError, mask::mask};
use chrono::{DateTime, Utc};
use hmac::{Hmac, Mac};
use http::HeaderMap;
use serde_json::Value;
use sha2::Sha256;

/// 1970 to 9999. Outside of it the value is broken, for example milliseconds sent as seconds.
const PLAUSIBLE_TIME: std::ops::Range<i64> = 0..253_402_300_800;
const MAX_ID: usize = 200;
const MAX_URL: usize = 2000;
const MAX_TITLE: usize = 500;
const MAX_TYPE: usize = 200;
const MAX_LOCATION: usize = 500;
const MAX_RELEASE: usize = 200;
const MAX_ENVIRONMENT: usize = 200;

pub struct Sentry;

impl Connector for Sentry {
    fn name(&self) -> &'static str {
        "sentry"
    }

    fn verify(&self, headers: &HeaderMap, body: &[u8], secret: &str) -> Result<(), SignalError> {
        // HMAC accepts an empty key, so without this check anyone could sign for a project
        // whose secret was never set.
        if secret.is_empty() {
            return Err(SignalError::Unauthorized);
        }
        let signature = headers
            .get("Sentry-Hook-Signature")
            .and_then(|value| hex::decode(value).ok())
            .ok_or(SignalError::Unauthorized)?;
        let mut mac = Hmac::<Sha256>::new_from_slice(secret.as_bytes())
            .map_err(|_| SignalError::Unauthorized)?;
        mac.update(body);
        // Constant time: comparing with `==` would leak how many bytes were right.
        mac.verify_slice(&signature)
            .map_err(|_| SignalError::Unauthorized)
    }

    fn parse(&self, headers: &HeaderMap, body: &[u8]) -> Result<Option<Signal>, SignalError> {
        let resource = headers.get("Sentry-Hook-Resource").map(|v| v.as_bytes());
        let pointer = match resource {
            Some(b"event_alert") => "/data/event",
            Some(b"error") => "/data/error",
            _ => return Ok(None),
        };
        let payload: Value =
            serde_json::from_slice(body).map_err(|e| SignalError::Invalid(e.to_string()))?;
        let event = payload
            .pointer(pointer)
            .ok_or_else(|| SignalError::Invalid(format!("{pointer} is missing")))?;
        to_signal(event).map(Some)
    }
}

fn to_signal(event: &Value) -> Result<Signal, SignalError> {
    let external_id = text(&event["event_id"])
        .map(|id| clip(id, MAX_ID))
        .filter(|id| !id.is_empty())
        .ok_or_else(|| SignalError::Invalid("event_id is missing".into()))?;

    // Chained exceptions are listed cause first; the last one is the one finally raised.
    let exception = event["exception"]["values"]
        .as_array()
        .and_then(|values| values.iter().rfind(|v| v.is_object()))
        .unwrap_or(&Value::Null);

    // Mask before clipping: a secret cut in half may no longer be recognised.
    let title = clip(&mask(&raw_title(event, exception)), MAX_TITLE);
    let exception_type = text(&exception["type"])
        .map(mask)
        .or_else(|| Some(title.split_once(':')?.0.trim().to_string()))
        .filter(|kind| !kind.is_empty())
        .unwrap_or_else(|| "message".into());

    Ok(Signal {
        external_id,
        environment: clip(
            text(&event["environment"])
                .or_else(|| tag(event, "environment"))
                .unwrap_or("production"),
            MAX_ENVIRONMENT,
        ),
        release: text(&event["release"])
            .or_else(|| text(&event["release"]["version"]))
            .map(|release| clip(release, MAX_RELEASE)),
        exception_type: clip(&exception_type, MAX_TYPE),
        title,
        frames: frames(exception),
        occurred_at: occurred_at(event).unwrap_or_else(Utc::now),
        url: text(&event["web_url"])
            // The link is shown to people, so `javascript:` and the like must not get through.
            .filter(|url| url.starts_with("https://") || url.starts_with("http://"))
            .map(|url| clip(url, MAX_URL)),
    })
}

fn raw_title(event: &Value, exception: &Value) -> String {
    if let Some(title) = text(&event["title"]).or_else(|| text(&event["message"])) {
        return title.to_string();
    }
    match (text(&exception["type"]), text(&exception["value"])) {
        (Some(kind), Some(value)) => format!("{kind}: {value}"),
        (Some(one), None) | (None, Some(one)) => one.to_string(),
        (None, None) => "Untitled event".into(),
    }
}

/// Sentry lists the oldest call first, a `Signal` the most recent first.
fn frames(exception: &Value) -> Vec<Frame> {
    exception["stacktrace"]["frames"]
        .as_array()
        .into_iter()
        .flatten()
        .rev()
        .filter_map(|frame| {
            let function = text(&frame["function"]);
            let file = ["filename", "abs_path", "module"]
                .iter()
                .find_map(|key| text(&frame[*key]))
                // A frame with neither file nor function says nothing.
                .or(function.and(Some("<unknown>")))?;
            Some(Frame {
                file: clip(file, MAX_LOCATION),
                function: function.map(|name| clip(name, MAX_LOCATION)),
                line: frame["lineno"].as_u64().and_then(|n| u32::try_from(n).ok()),
                in_app: frame["in_app"].as_bool().unwrap_or(false),
            })
        })
        .collect()
}

fn occurred_at(event: &Value) -> Option<DateTime<Utc>> {
    let from_text = |value| DateTime::parse_from_rfc3339(text(value)?).ok();
    from_text(&event["datetime"])
        .map(|time| time.with_timezone(&Utc))
        .or_else(|| {
            let seconds = event["timestamp"].as_f64()?;
            // An `as` cast from float saturates, and out-of-range times then give `None`.
            #[allow(clippy::cast_possible_truncation)]
            DateTime::from_timestamp_micros((seconds * 1e6).round() as i64)
        })
        .filter(|time| PLAUSIBLE_TIME.contains(&time.timestamp()))
}

/// Finds a tag written as `["key", "value"]` or `{"key": ..., "value": ...}`.
fn tag<'a>(event: &'a Value, name: &str) -> Option<&'a str> {
    event["tags"].as_array()?.iter().find_map(|tag| {
        let (key, value) = match tag {
            Value::Array(pair) => (pair.first()?, pair.get(1)?),
            _ => (&tag["key"], &tag["value"]),
        };
        text(key).filter(|key| *key == name).and(text(value))
    })
}

/// A trimmed, non-empty string. Anything else counts as missing.
fn text(value: &Value) -> Option<&str> {
    value.as_str().map(str::trim).filter(|s| !s.is_empty())
}

/// Cuts to `max` characters, never inside one. Also drops NUL, which PHP puts in the names of
/// anonymous classes and PostgreSQL refuses to store.
fn clip(text: &str, max: usize) -> String {
    text.chars().filter(|c| *c != '\0').take(max).collect()
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::{fingerprint, suspect_frame};
    use serde_json::json;

    const ALERT: &[u8] = include_bytes!("../fixtures/sentry_event_alert.json");
    const ERROR: &[u8] = include_bytes!("../fixtures/sentry_error.json");
    const SECRET: &str = "test-secret";

    fn headers(name: &'static str, value: &str) -> HeaderMap {
        let mut headers = HeaderMap::new();
        headers.insert(name, value.parse().unwrap());
        headers
    }

    fn sign(body: &[u8], secret: &str) -> String {
        let mut mac = Hmac::<Sha256>::new_from_slice(secret.as_bytes()).unwrap();
        mac.update(body);
        hex::encode(mac.finalize().into_bytes())
    }

    fn verify(signature: &str, body: &[u8], secret: &str) -> bool {
        Sentry
            .verify(&headers("Sentry-Hook-Signature", signature), body, secret)
            .is_ok()
    }

    fn parse(resource: &str, body: &[u8]) -> Result<Option<Signal>, SignalError> {
        Sentry.parse(&headers("Sentry-Hook-Resource", resource), body)
    }

    fn parse_event(event: &Value) -> Signal {
        let body = json!({ "data": { "error": event } }).to_string();
        parse("error", body.as_bytes()).unwrap().unwrap()
    }

    #[test]
    fn accepts_only_a_correct_signature() {
        let good = sign(ALERT, SECRET);
        assert!(verify(&good, ALERT, SECRET));
        assert!(!verify(&good, ERROR, SECRET));
        assert!(!verify(&good, ALERT, "other"));
        assert!(!verify(&good[..32], ALERT, SECRET));
        assert!(!verify("", ALERT, SECRET));
        assert!(!verify("not hex", ALERT, SECRET));
        assert!(!verify(&sign(ALERT, ""), ALERT, ""));
        assert!(Sentry.verify(&HeaderMap::new(), ALERT, SECRET).is_err());
    }

    #[test]
    fn signature_matches_a_published_hmac_vector() {
        // RFC 4231, test case 2.
        assert!(verify(
            "5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843",
            b"what do ya want for nothing?",
            "Jefe"
        ));
    }

    #[test]
    fn parses_an_event_alert() {
        let signal = parse("event_alert", ALERT).unwrap().unwrap();
        assert_eq!(signal.external_id, "0a1b2c3d4e5f60718293a4b5c6d7e8f9");
        assert_eq!(signal.environment, "staging");
        assert_eq!(signal.release.as_deref(), Some("shop@1.4.0"));
        assert_eq!(signal.exception_type, r"Illuminate\Database\QueryException");
        assert!(signal.title.contains("[masked]"));
        assert!(!signal.title.contains("jane@example.com"));
        assert_eq!(
            signal.occurred_at.to_rfc3339(),
            "2026-01-15T10:30:00.123+00:00"
        );
        assert!(
            signal
                .url
                .unwrap()
                .starts_with("https://sentry.example.com/")
        );
        // Most recent call first: the vendor frame is on top, the app frame is the suspect.
        assert_eq!(signal.frames.len(), 4);
        assert!(signal.frames[0].file.contains("/vendor/"));
        assert!(!signal.frames[0].in_app);
    }

    #[test]
    fn finds_the_application_frame() {
        let signal = parse("event_alert", ALERT).unwrap().unwrap();
        let frame = suspect_frame(&signal).unwrap();
        assert_eq!(frame.file, "/app/Services/OrderService.php");
        assert_eq!(frame.line, Some(58));
        assert_eq!(fingerprint(&signal).len(), 64);
    }

    #[test]
    fn parses_an_error_and_uses_the_last_exception() {
        let signal = parse("error", ERROR).unwrap().unwrap();
        assert_eq!(signal.exception_type, "CheckoutError");
        assert_eq!(signal.environment, "production");
        assert_eq!(signal.release.as_deref(), Some("2026.1.0"));
        assert_eq!(signal.occurred_at.timestamp_millis(), 1_768_473_000_500);
        assert_eq!(signal.frames[0].file, "shop/checkout.py");
        assert_eq!(signal.frames[0].function.as_deref(), Some("pay"));
    }

    #[test]
    fn ignores_other_resources() {
        assert!(parse("installation", b"{}").unwrap().is_none());
        assert!(Sentry.parse(&HeaderMap::new(), ALERT).unwrap().is_none());
    }

    #[test]
    fn rejects_unusable_payloads() {
        for body in [
            "not json",
            "[]",
            r#"{"data":{}}"#,
            r#"{"data":{"error":null}}"#,
            r#"{"data":{"error":{"event_id":""}}}"#,
            r#"{"data":{"error":{"event_id":5}}}"#,
        ] {
            let result = parse("error", body.as_bytes());
            assert!(matches!(result, Err(SignalError::Invalid(_))), "{body}");
        }
    }

    #[test]
    fn tolerates_wrong_types_everywhere() {
        for junk in [
            json!(null),
            json!(7),
            json!("x"),
            json!([null, 1]),
            json!({"a": 1}),
        ] {
            let mut event = json!({ "event_id": "1" });
            for key in [
                "title",
                "release",
                "datetime",
                "timestamp",
                "web_url",
                "tags",
                "exception",
                "environment",
            ] {
                event[key] = junk.clone();
            }
            parse_event(&event);
            for exception in [
                json!([junk]),
                json!([{ "type": junk, "value": junk, "stacktrace": junk }]),
                json!([{ "stacktrace": { "frames": [junk, { "filename": junk, "lineno": junk }] } }]),
            ] {
                parse_event(&json!({ "event_id": "1", "exception": { "values": exception } }));
            }
        }
        let before = Utc::now();
        // The second one is in milliseconds, the last one is before 1970.
        for time in [json!(1e300), json!(1_768_473_000_500_u64), json!(-5)] {
            let signal = parse_event(&json!({ "event_id": "1", "timestamp": time }));
            assert!(signal.occurred_at >= before, "{time}");
        }
        let signal = parse_event(&json!({ "event_id": "1", "datetime": "1900-01-01T00:00:00Z" }));
        assert!(signal.occurred_at >= before);
        assert_eq!(signal.exception_type, "message");
        assert_eq!(signal.environment, "production");
    }

    #[test]
    fn falls_back_to_the_title_for_the_type() {
        let kind = |title| parse_event(&json!({ "event_id": "1", "title": title })).exception_type;
        assert_eq!(kind("PaymentError: card declined"), "PaymentError");
        assert_eq!(kind("Disk almost full"), "message");
        assert_eq!(kind(": odd"), "message");
    }

    #[test]
    fn reads_the_environment() {
        let environment = |event: Value| parse_event(&event).environment;
        let tags = json!([null, ["level", null], { "key": "environment", "value": "qa" }]);
        assert_eq!(environment(json!({ "event_id": "1", "tags": tags })), "qa");
        assert_eq!(
            environment(json!({ "event_id": "1", "tags": tags, "environment": "dev" })),
            "dev"
        );
        let empty = json!([["environment", null]]);
        assert_eq!(
            environment(json!({ "event_id": "1", "tags": empty })),
            "production"
        );
    }

    #[test]
    fn clips_long_text_on_character_boundaries() {
        let long = "é\0".repeat(2000);
        let signal = parse_event(&json!({
            "event_id": "1", "title": long, "release": long,
            "exception": { "values": [{
                "type": long,
                "stacktrace": { "frames": [{ "filename": long, "function": long }] },
            }] },
        }));
        assert_eq!(signal.title, "é".repeat(500));
        assert_eq!(signal.exception_type, "é".repeat(200));
        assert_eq!(signal.release, Some("é".repeat(200)));
        assert_eq!(signal.frames[0].file, "é".repeat(500));
        assert_eq!(signal.frames[0].function, Some("é".repeat(500)));
    }

    #[test]
    fn drops_blank_releases_and_unsafe_links() {
        let signal = parse_event(&json!({
            "event_id": "1", "release": "  ", "web_url": "javascript:alert(1)",
        }));
        assert_eq!(signal.release, None);
        assert_eq!(signal.url, None);
    }
}
