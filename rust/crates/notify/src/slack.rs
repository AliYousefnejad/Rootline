//! Slack incoming webhooks: <https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks>.

use crate::http::Endpoint;
use crate::{Channel, Message, NotifyError, required, text};
use async_trait::async_trait;
use serde_json::json;

/// Slack cuts at 40,000 characters. Escaping can make the text five times
/// longer, so this stays well below that.
const MAX_TEXT: usize = 4000;

pub(crate) struct Slack {
    name: String,
    endpoint: Endpoint,
}

impl Slack {
    pub(crate) fn new(name: &str, webhook_url: &str) -> Result<Self, NotifyError> {
        let url = required(name, "webhook_url", webhook_url)?;
        Ok(Self {
            name: name.to_owned(),
            endpoint: Endpoint::new(name, "webhook_url", url)?,
        })
    }
}

/// Without this, `<!channel>` in an error title would notify everyone.
fn escape(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
}

#[async_trait]
impl Channel for Slack {
    fn name(&self) -> &str {
        &self.name
    }

    async fn send(&self, message: &Message) -> Result<(), NotifyError> {
        let body = json!({ "text": escape(&text::compose(message, MAX_TEXT)) });
        let response = self.endpoint.post(&body).await?;
        self.endpoint.check(response).await?;
        tracing::debug!(channel = %self.name, "notification sent");
        Ok(())
    }
}
