//! Sends through every channel type to a local HTTP server.

use axum::{
    Router,
    extract::State,
    http::{HeaderMap, StatusCode, Uri},
    response::IntoResponse,
};
use rootline_notify::{Channel, ChannelConfig, Message, NotifyError, build};
use serde_json::{Value, json};
use std::sync::{Arc, Mutex};
use std::time::Duration;

const TOKEN: &str = "123456:AAsecretTokenValue";
const SECRET_PATH: &str = "/services/T0000/B0000/hookSecretValue";

type Requests = Arc<Mutex<Vec<(String, Value)>>>;

#[derive(Clone)]
struct Reply {
    status: u16,
    headers: Vec<(&'static str, &'static str)>,
    body: String,
    requests: Requests,
}

async fn handle(State(reply): State<Reply>, uri: Uri, body: String) -> impl IntoResponse {
    let json = serde_json::from_str(&body).unwrap();
    reply.requests.lock().unwrap().push((uri.to_string(), json));
    let mut headers = HeaderMap::new();
    for (name, value) in reply.headers {
        headers.insert(name, value.parse().unwrap());
    }
    (
        StatusCode::from_u16(reply.status).unwrap(),
        headers,
        reply.body,
    )
}

/// Starts a server that always gives the same reply. Returns its base URL.
async fn serve(
    status: u16,
    headers: Vec<(&'static str, &'static str)>,
    body: impl ToString,
) -> (String, Requests) {
    let requests = Requests::default();
    let app = Router::new().fallback(handle).with_state(Reply {
        status,
        headers,
        body: body.to_string(),
        requests: requests.clone(),
    });
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let url = format!("http://{}", listener.local_addr().unwrap());
    tokio::spawn(async move { axum::serve(listener, app).await.unwrap() });
    (url, requests)
}

/// A URL on which nothing listens.
async fn refused() -> String {
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    format!("http://{}", listener.local_addr().unwrap())
}

fn channel(config: Value) -> Box<dyn Channel> {
    build(&serde_json::from_value(config).unwrap()).unwrap()
}

fn telegram(base: &str) -> Box<dyn Channel> {
    channel(json!({
        "type": "telegram", "name": "ops", "bot_token": TOKEN, "chat_id": "-100", "api_url": base,
    }))
}

fn slack(base: &str) -> Box<dyn Channel> {
    channel(json!({"type": "slack", "name": "team", "webhook_url": format!("{base}{SECRET_PATH}")}))
}

fn webhook(base: &str) -> Box<dyn Channel> {
    channel(json!({"type": "webhook", "name": "hook", "url": format!("{base}{SECRET_PATH}")}))
}

fn message() -> Message {
    Message {
        reason: "new".into(),
        project: "shop".into(),
        environment: "production".into(),
        title: "Oops <!channel> & co".into(),
        location: Some("src/cart.ts:42".into()),
        commit: Some("0123456789abcdef".into()),
        url: "https://rootline.test/i/1".into(),
    }
}

async fn error(channel: &dyn Channel) -> NotifyError {
    let error = channel.send(&message()).await.unwrap_err();
    let shown = format!("{error} {error:?}");
    assert!(!shown.contains("AAsecretTokenValue"), "{shown}");
    assert!(!shown.contains("hookSecretValue"), "{shown}");
    error
}

fn assert_retry(error: &NotifyError, seconds: Option<u64>) {
    match error {
        NotifyError::Retry { after, .. } => {
            assert_eq!(*after, seconds.map(Duration::from_secs));
        }
        NotifyError::Permanent(_) => panic!("expected a retry: {error}"),
    }
}

fn permanent(error: NotifyError) -> String {
    match error {
        NotifyError::Permanent(reason) => reason,
        NotifyError::Retry { .. } => panic!("expected a permanent error: {error}"),
    }
}

#[tokio::test]
async fn telegram_sends_plain_text() {
    let (url, requests) = serve(200, vec![], json!({"ok": true, "result": {}})).await;
    // A trailing slash in `api_url` is harmless.
    telegram(&format!("{url}/")).send(&message()).await.unwrap();
    assert_eq!(
        *requests.lock().unwrap(),
        [(
            format!("/bot{TOKEN}/sendMessage"),
            json!({
                "chat_id": "-100",
                "text": "New error in shop (production)\nOops <!channel> & co\nsrc/cart.ts:42\n\
                         Commit 0123456789\nhttps://rootline.test/i/1",
                "link_preview_options": {"is_disabled": true},
            })
        )]
    );
}

#[tokio::test]
async fn telegram_cuts_long_emoji_titles() {
    let (url, requests) = serve(200, vec![], json!({"ok": true})).await;
    let message = Message {
        title: "🔥".repeat(5000),
        ..message()
    };
    telegram(&url).send(&message).await.unwrap();
    let requests = requests.lock().unwrap();
    let text = requests[0].1["text"].as_str().unwrap();
    assert!(text.encode_utf16().count() <= 4096);
    assert!(text.ends_with(&message.url));
}

#[tokio::test]
async fn telegram_rate_limit() {
    let body = json!({
        "ok": false, "error_code": 429, "description": "Too Many Requests: retry after 7",
        "parameters": {"retry_after": 7},
    });
    let (url, _) = serve(429, vec![], body).await;
    assert_retry(&error(&*telegram(&url)).await, Some(7));
}

#[tokio::test]
async fn telegram_permanent_error_has_the_description() {
    let body =
        json!({"ok": false, "error_code": 400, "description": "Bad Request: chat not found"});
    let (url, _) = serve(400, vec![], body).await;
    assert_eq!(
        permanent(error(&*telegram(&url)).await),
        "HTTP 400: Bad Request: chat not found"
    );
}

#[tokio::test]
async fn telegram_server_errors_and_foreign_replies_are_retried() {
    let body = json!({"ok": false, "error_code": 500, "description": "Internal"});
    let (url, _) = serve(500, vec![], body).await;
    assert_retry(&error(&*telegram(&url)).await, None);
    let (url, _) = serve(502, vec![], "<html>Bad gateway</html>").await;
    assert_retry(&error(&*telegram(&url)).await, None);
    let (url, _) = serve(200, vec![], "<html>Log in</html>").await;
    assert_retry(&error(&*telegram(&url)).await, None);
}

#[tokio::test]
async fn echoed_secrets_are_scrubbed_before_cutting() {
    // The secret crosses the 200 character limit.
    let description = format!("{} {TOKEN} {}", "x".repeat(185), "y".repeat(500));
    let body = json!({"ok": false, "error_code": 400, "description": description});
    let (url, _) = serve(400, vec![], body).await;
    let reason = permanent(error(&*telegram(&url)).await);
    assert!(!reason.contains("123456"), "{reason}");
    assert_eq!(reason.chars().count(), "HTTP 400: ".len() + 200);

    let echo = format!("no hook at {}", SECRET_PATH.replace('/', "\\/"));
    let (url, _) = serve(404, vec![], echo).await;
    assert!(permanent(error(&*slack(&url)).await).contains("[redacted]"));
    assert!(permanent(error(&*webhook(&url)).await).contains("[redacted]"));
}

#[tokio::test]
async fn refused_connections_are_retried_without_secrets() {
    let url = refused().await;
    for channel in [telegram(&url), slack(&url), webhook(&url)] {
        // `error` checks that no secret is shown.
        let error = error(&*channel).await;
        assert_retry(&error, None);
        assert!(!error.to_string().contains("/services"), "{error}");
    }
}

#[tokio::test]
async fn slack_escapes_mentions() {
    let (url, requests) = serve(200, vec![], "ok").await;
    slack(&url).send(&message()).await.unwrap();
    let requests = requests.lock().unwrap();
    assert_eq!(requests[0].0, SECRET_PATH);
    assert_eq!(
        requests[0].1,
        json!({
            "text": "New error in shop (production)\nOops &lt;!channel&gt; &amp; co\n\
                     src/cart.ts:42\nCommit 0123456789\nhttps://rootline.test/i/1",
        })
    );
}

#[tokio::test]
async fn slack_and_webhook_errors() {
    for make in [slack, webhook] {
        let (url, _) = serve(429, vec![("retry-after", "30")], "rate_limited").await;
        assert_retry(&error(&*make(&url)).await, Some(30));
        let (url, _) = serve(500, vec![], "").await;
        assert_retry(&error(&*make(&url)).await, None);
        let (url, _) = serve(400, vec![], "invalid_payload").await;
        assert_eq!(
            permanent(error(&*make(&url)).await),
            "HTTP 400: invalid_payload"
        );
    }
}

#[tokio::test]
async fn webhook_posts_the_message() {
    let (url, requests) = serve(204, vec![], "").await;
    webhook(&url).send(&message()).await.unwrap();
    assert_eq!(
        requests.lock().unwrap()[0],
        (
            SECRET_PATH.to_owned(),
            serde_json::to_value(message()).unwrap()
        )
    );
}

#[tokio::test]
async fn redirects_are_not_followed() {
    let (target, requests) = serve(200, vec![], "ok").await;
    let location: &'static str = target.leak();
    let (url, _) = serve(307, vec![("location", location)], "").await;
    permanent(error(&*webhook(&url)).await);
    assert!(requests.lock().unwrap().is_empty());
}

#[test]
fn config_from_json() {
    let config: Vec<ChannelConfig> = serde_json::from_value(json!([
        {"type": "telegram", "name": "ops", "bot_token": TOKEN, "chat_id": -100_123},
        {"type": "slack", "name": "team", "webhook_url": "https://hooks.slack.com/services/x"},
        {"type": "webhook", "name": "hook", "url": "https://example.com/x"},
    ]))
    .unwrap();
    match &config[0] {
        ChannelConfig::Telegram {
            chat_id, api_url, ..
        } => {
            assert_eq!(chat_id, "-100123");
            assert_eq!(api_url, "https://api.telegram.org");
        }
        other => panic!("{other:?}"),
    }
    assert!(matches!(config[1], ChannelConfig::Slack { .. }));
    assert!(matches!(config[2], ChannelConfig::Webhook { .. }));
    for (config, name) in config.iter().zip(["ops", "team", "hook"]) {
        assert_eq!(config.name(), name);
        assert_eq!(build(config).unwrap().name(), name);
    }

    let shown = format!("{config:?}");
    for secret in [TOKEN, "hooks.slack.com", "example.com"] {
        assert!(!shown.contains(secret), "{shown}");
    }
}

#[test]
fn invalid_settings_name_the_channel_but_not_the_value() {
    for (config, setting) in [
        (
            json!({"type": "telegram", "name": "ops", "bot_token": " ", "chat_id": "1"}),
            "bot_token",
        ),
        (
            json!({"type": "telegram", "name": "ops", "bot_token": "sec/ret", "chat_id": "1"}),
            "bot_token",
        ),
        (
            json!({"type": "telegram", "name": "ops", "bot_token": TOKEN, "chat_id": ""}),
            "chat_id",
        ),
        (
            json!({"type": "slack", "name": "ops", "webhook_url": ""}),
            "webhook_url",
        ),
        (json!({"type": "webhook", "name": "ops", "url": ""}), "url"),
        (
            json!({"type": "webhook", "name": "ops", "url": "sec/ret"}),
            "url",
        ),
    ] {
        let config: ChannelConfig = serde_json::from_value(config).unwrap();
        let reason = permanent(build(&config).err().unwrap());
        assert!(
            reason.starts_with(&format!("channel `ops`: {setting} ")),
            "{reason}"
        );
        assert!(!reason.contains("sec/ret"), "{reason}");
    }
}
