//! The HTTP side shared by all channels: one client, error classification and
//! removal of secrets from anything that ends up in an error.

use crate::{NotifyError, invalid, text};
use reqwest::{Client, Response, StatusCode, Url, header::RETRY_AFTER, redirect::Policy};
use serde::Serialize;
use std::error::Error;
use std::sync::OnceLock;
use std::time::Duration;

const CONNECT_TIMEOUT: Duration = Duration::from_secs(5);
const TOTAL_TIMEOUT: Duration = Duration::from_secs(10);
/// Longest description from a remote server kept in an error.
const MAX_DESCRIPTION: usize = 200;
/// Replies are small; stop reading a server that sends more.
const MAX_BODY: usize = 64 * 1024;
/// A server cannot postpone a notification for longer than this.
const MAX_RETRY_AFTER: u64 = 24 * 60 * 60;
/// URL parts at least this long are scrubbed on their own.
const MIN_SECRET_PART: usize = 8;

/// All channels share one connection pool.
fn client() -> Result<Client, NotifyError> {
    static CLIENT: OnceLock<Client> = OnceLock::new();
    if let Some(client) = CLIENT.get() {
        return Ok(client.clone());
    }
    let client = Client::builder()
        .user_agent(concat!("rootline/", env!("CARGO_PKG_VERSION")))
        .connect_timeout(CONNECT_TIMEOUT)
        .timeout(TOTAL_TIMEOUT)
        // A redirect could carry the message, or a secret, to another host.
        .redirect(Policy::none())
        .build()
        .map_err(|error| {
            NotifyError::Permanent(format!("cannot create the HTTP client: {error}"))
        })?;
    Ok(CLIENT.get_or_init(|| client).clone())
}

/// Where a channel posts to. Deliberately not `Debug`: the URL is a secret.
pub(crate) struct Endpoint {
    client: Client,
    url: Url,
    /// Longest first, so a whole URL is replaced before its parts.
    secrets: Vec<String>,
}

impl Endpoint {
    /// `setting` is the config key to blame if `url` is not usable.
    pub(crate) fn new(channel: &str, setting: &str, url: &str) -> Result<Self, NotifyError> {
        let parsed = Url::parse(url)
            .ok()
            .filter(|url| matches!(url.scheme(), "http" | "https"))
            .ok_or_else(|| invalid(channel, setting, "is not a valid http(s) URL"))?;

        let mut secrets = vec![url.to_owned(), parsed.to_string()];
        // A server may echo only part of the URL, or escape its slashes.
        secrets.extend(
            parsed
                .path()
                .split('/')
                .chain(parsed.query().unwrap_or_default().split(['&', '=']))
                .chain([parsed.username(), parsed.password().unwrap_or_default()])
                .filter(|part| part.len() >= MIN_SECRET_PART)
                .map(str::to_owned),
        );
        let mut endpoint = Self {
            client: client()?,
            url: parsed,
            secrets,
        };
        endpoint.sort_secrets();
        Ok(endpoint)
    }

    /// Also scrubs `secret`, which must not be empty.
    pub(crate) fn hide(mut self, secret: &str) -> Self {
        self.secrets.push(secret.to_owned());
        self.sort_secrets();
        self
    }

    fn sort_secrets(&mut self) {
        self.secrets
            .sort_by_key(|secret| std::cmp::Reverse(secret.len()));
    }

    /// Posts `body` as JSON. Any HTTP status is `Ok`; no reply is a retry.
    pub(crate) async fn post(&self, body: &impl Serialize) -> Result<Response, NotifyError> {
        self.client
            .post(self.url.clone())
            .json(body)
            .send()
            .await
            .map_err(|error| NotifyError::Retry {
                reason: self.clean(&with_causes(&error.without_url())),
                after: None,
            })
    }

    /// `Ok` for a 2xx status, otherwise the matching error.
    pub(crate) async fn check(&self, mut response: Response) -> Result<(), NotifyError> {
        let status = response.status();
        if status.is_success() {
            return Ok(());
        }
        let after = retry_after(&response);
        let body = read_body(&mut response).await;
        Err(self.failure(status, after, &String::from_utf8_lossy(&body)))
    }

    /// Classifies a failed request: 429, 5xx and anything with a wait time are
    /// temporary, the rest is permanent.
    pub(crate) fn failure(
        &self,
        status: StatusCode,
        after: Option<Duration>,
        description: &str,
    ) -> NotifyError {
        let description = self.clean(description);
        let reason = if description.is_empty() {
            format!("HTTP {}", status.as_u16())
        } else {
            format!("HTTP {}: {description}", status.as_u16())
        };
        if after.is_some() || status == StatusCode::TOO_MANY_REQUESTS || status.is_server_error() {
            NotifyError::Retry { reason, after }
        } else {
            NotifyError::Permanent(reason)
        }
    }

    /// Removes secrets, then shortens. The order matters: cutting first could
    /// leave half a secret that no longer matches.
    fn clean(&self, description: &str) -> String {
        let scrubbed = self
            .secrets
            .iter()
            .fold(description.to_owned(), |text, secret| {
                text.replace(secret.as_str(), "[redacted]")
            });
        text::truncate(&text::one_line(&scrubbed), MAX_DESCRIPTION)
    }
}

/// `reqwest` only says "error sending request"; the causes say why.
fn with_causes(error: &reqwest::Error) -> String {
    let mut text = error.to_string();
    let mut cause = error.source();
    while let Some(error) = cause {
        text.push_str(": ");
        text.push_str(&error.to_string());
        cause = error.source();
    }
    text
}

/// Reads up to [`MAX_BODY`] bytes. A broken connection yields what arrived.
pub(crate) async fn read_body(response: &mut Response) -> Vec<u8> {
    let mut body = Vec::new();
    while let Ok(Some(chunk)) = response.chunk().await {
        let room = MAX_BODY - body.len();
        body.extend_from_slice(&chunk[..chunk.len().min(room)]);
        if body.len() == MAX_BODY {
            break;
        }
    }
    body
}

/// The `Retry-After` header in seconds. The rarer date form is ignored.
pub(crate) fn retry_after(response: &Response) -> Option<Duration> {
    let header = response.headers().get(RETRY_AFTER)?.to_str().ok()?;
    header.trim().parse().ok().map(wait)
}

pub(crate) fn wait(seconds: u64) -> Duration {
    Duration::from_secs(seconds.min(MAX_RETRY_AFTER))
}
