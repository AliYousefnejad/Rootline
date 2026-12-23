//! Telegram Bot API: <https://core.telegram.org/bots/api#sendmessage>.

use crate::http::{Endpoint, read_body, retry_after, wait};
use crate::{Channel, Message, NotifyError, invalid, required, text};
use async_trait::async_trait;
use reqwest::StatusCode;
use serde::Deserialize;
use serde_json::json;

/// Telegram counts UTF-16 units.
const MAX_TEXT: usize = 4096;

pub(crate) struct Telegram {
    name: String,
    chat_id: String,
    endpoint: Endpoint,
}

#[derive(Deserialize)]
struct Reply {
    ok: bool,
    error_code: Option<u16>,
    #[serde(default)]
    description: String,
    parameters: Option<Parameters>,
}

#[derive(Deserialize)]
struct Parameters {
    retry_after: Option<u64>,
}

impl Telegram {
    pub(crate) fn new(
        name: &str,
        bot_token: &str,
        chat_id: &str,
        api_url: &str,
    ) -> Result<Self, NotifyError> {
        let token = required(name, "bot_token", bot_token)?;
        let chat_id = required(name, "chat_id", chat_id)?;
        let api_url = required(name, "api_url", api_url)?.trim_end_matches('/');
        // The token becomes part of the URL path.
        if !token
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, ':' | '_' | '-'))
        {
            return Err(invalid(name, "bot_token", "contains invalid characters"));
        }

        let url = format!("{api_url}/bot{token}/sendMessage");
        let mut endpoint = Endpoint::new(name, "api_url", &url)?.hide(token);
        // The part after the bot id is the actual secret.
        if let Some((_, secret)) = token.split_once(':')
            && !secret.is_empty()
        {
            endpoint = endpoint.hide(secret);
        }
        Ok(Self {
            name: name.to_owned(),
            chat_id: chat_id.to_owned(),
            endpoint,
        })
    }
}

#[async_trait]
impl Channel for Telegram {
    fn name(&self) -> &str {
        &self.name
    }

    async fn send(&self, message: &Message) -> Result<(), NotifyError> {
        // No `parse_mode`: the title is untrusted and must stay plain text.
        let body = json!({
            "chat_id": self.chat_id,
            "text": text::compose(message, MAX_TEXT),
            "link_preview_options": { "is_disabled": true },
        });
        let mut response = self.endpoint.post(&body).await?;
        let status = response.status();
        let header = retry_after(&response);
        let body = read_body(&mut response).await;

        let Ok(reply) = serde_json::from_slice::<Reply>(&body) else {
            // Not from Telegram, for example an error page of a proxy.
            if status.is_success() {
                return Err(NotifyError::Retry {
                    reason: "the reply is not a Telegram reply; check api_url".into(),
                    after: header,
                });
            }
            let body = String::from_utf8_lossy(&body);
            return Err(self.endpoint.failure(status, header, &body));
        };
        if reply.ok && status.is_success() {
            tracing::debug!(channel = %self.name, "notification sent");
            return Ok(());
        }
        let code = reply
            .error_code
            .and_then(|code| StatusCode::from_u16(code).ok())
            .unwrap_or(status);
        let after = reply
            .parameters
            .and_then(|parameters| parameters.retry_after)
            .map(wait)
            .or(header);
        Err(self.endpoint.failure(code, after, &reply.description))
    }
}
