//! Checks this version against the cases in `/spec`, which every version of Rootline must pass.
//! After an intended change of behaviour, run
//! `UPDATE_SPEC=1 cargo test -p rootline-signal --test spec` and review the diff.
use http::HeaderMap;
use rootline_signal::{SignalError, connector, fingerprint, mask, suspect_frame};
use serde_json::{Value, json};
use std::{env, fs, path::PathBuf};

fn check(file: &str, output: impl Fn(&Value) -> Value) {
    let path = PathBuf::from(env!("CARGO_MANIFEST_DIR"))
        .join("../../../spec")
        .join(file);
    let mut cases: Vec<Value> = serde_json::from_str(&fs::read_to_string(&path).unwrap()).unwrap();
    let update = env::var_os("UPDATE_SPEC").is_some();
    for case in &mut cases {
        let actual = output(&case["input"]);
        if update {
            case["output"] = actual;
        } else {
            assert_eq!(case["output"], actual, "{file}: {}", case["name"]);
        }
    }
    if update {
        let text = serde_json::to_string_pretty(&cases).unwrap();
        fs::write(&path, text + "\n").unwrap();
    }
}

#[test]
fn masking() {
    check("mask.json", |input| json!(mask(input.as_str().unwrap())));
}

#[test]
fn sentry_events() {
    check("sentry.json", |input| {
        let mut headers = HeaderMap::new();
        let resource = input["resource"].as_str().unwrap();
        headers.insert("sentry-hook-resource", resource.parse().unwrap());
        let body = input["body"].to_string();
        let parsed = connector("sentry")
            .unwrap()
            .parse(&headers, body.as_bytes());
        match parsed {
            Ok(None) => json!("ignored"),
            Err(SignalError::Invalid(_)) => json!("invalid"),
            Err(SignalError::Unauthorized) => json!("unauthorized"),
            Ok(Some(signal)) => {
                let mut output = serde_json::to_value(&signal).unwrap();
                output["occurred_at"] = json!(signal.occurred_at.timestamp_millis());
                output["fingerprint"] = json!(fingerprint(&signal));
                output["suspect"] = json!(suspect_frame(&signal));
                output
            }
        }
    });
}
