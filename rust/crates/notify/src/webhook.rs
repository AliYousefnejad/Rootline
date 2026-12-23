//! Posts the [`Message`] as JSON to any URL.

use crate::http::Endpoint;
use crate::{Channel, Message, NotifyError, required};
use async_trait::async_trait;

pub(crate) struct Webhook {
    name: String,
    endpoint: Endpoint,
}

impl Webhook {
    pub(crate) fn new(name: &str, url: &str) -> Result<Self, NotifyError> {
        let url = required(name, "url", url)?;
        Ok(Self {
            name: name.to_owned(),
            endpoint: Endpoint::new(name, "url", url)?,
        })
    }
}

#[async_trait]
impl Channel for Webhook {
    fn name(&self) -> &str {
        &self.name
    }

    async fn send(&self, message: &Message) -> Result<(), NotifyError> {
        let response = self.endpoint.post(message).await?;
        self.endpoint.check(response).await?;
        tracing::debug!(channel = %self.name, "notification sent");
        Ok(())
    }
}
