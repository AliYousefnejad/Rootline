//! Sends incident messages to configurable channels.
//!
//! Turn each [`ChannelConfig`] into a [`Channel`] with [`build`], then call
//! [`Channel::send`]. Tokens and webhook URLs are secrets: they never appear in
//! errors, logs or `Debug` output.

mod http;
mod slack;
mod telegram;
mod text;
mod webhook;

use async_trait::async_trait;
use serde::{Deserialize, Deserializer};
use std::fmt;
use std::time::Duration;

/// One entry under `settings.notifications` in the config file.
/// `name` identifies the channel in the database and must be unique.
#[derive(Clone, Deserialize)]
#[serde(tag = "type", rename_all = "lowercase")]
pub enum ChannelConfig {
    /// A Telegram bot that writes to one chat.
    Telegram {
        name: String,
        /// Secret.
        bot_token: String,
        /// A numeric id or `@channelname`. An unquoted number is accepted.
        #[serde(deserialize_with = "string_or_integer")]
        chat_id: String,
        #[serde(default = "telegram_api")]
        api_url: String,
    },
    /// A Slack incoming webhook. The URL is a secret.
    Slack { name: String, webhook_url: String },
    /// Posts the [`Message`] as JSON to any URL. The URL is treated as a secret.
    Webhook { name: String, url: String },
}

fn telegram_api() -> String {
    "https://api.telegram.org".into()
}

/// Chat ids are usually negative numbers, which YAML reads as integers.
fn string_or_integer<'de, D: Deserializer<'de>>(deserializer: D) -> Result<String, D::Error> {
    #[derive(Deserialize)]
    #[serde(untagged)]
    enum Value {
        Text(String),
        Integer(i64),
    }
    Ok(match Value::deserialize(deserializer)? {
        Value::Text(text) => text,
        Value::Integer(number) => number.to_string(),
    })
}

impl ChannelConfig {
    /// The unique name of this channel.
    #[must_use]
    pub fn name(&self) -> &str {
        match self {
            Self::Telegram { name, .. } | Self::Slack { name, .. } | Self::Webhook { name, .. } => {
                name
            }
        }
    }
}

/// Written by hand so that secrets cannot reach a log.
impl fmt::Debug for ChannelConfig {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        const HIDDEN: &str = "[redacted]";
        match self {
            // `api_url` is hidden too: a proxy URL may carry credentials.
            Self::Telegram { name, chat_id, .. } => f
                .debug_struct("Telegram")
                .field("name", name)
                .field("bot_token", &HIDDEN)
                .field("chat_id", chat_id)
                .field("api_url", &HIDDEN)
                .finish(),
            Self::Slack { name, .. } => f
                .debug_struct("Slack")
                .field("name", name)
                .field("webhook_url", &HIDDEN)
                .finish(),
            Self::Webhook { name, .. } => f
                .debug_struct("Webhook")
                .field("name", name)
                .field("url", &HIDDEN)
                .finish(),
        }
    }
}

/// What to tell people about one incident.
#[derive(Debug, Clone, PartialEq, Eq, serde::Serialize)]
pub struct Message {
    /// `new` or `regression`.
    pub reason: String,
    pub project: String,
    pub environment: String,
    pub title: String,
    pub location: Option<String>,
    pub commit: Option<String>,
    pub url: String,
}

#[derive(Debug, thiserror::Error)]
pub enum NotifyError {
    /// Worth trying again, after `after` if the service said so.
    #[error("temporary failure: {reason}")]
    Retry {
        reason: String,
        after: Option<Duration>,
    },
    /// Trying again will not help (wrong token, wrong chat).
    #[error("permanent failure: {0}")]
    Permanent(String),
}

/// Implement this to support a new channel type, then add it to [`build`].
#[async_trait]
pub trait Channel: Send + Sync {
    fn name(&self) -> &str;
    async fn send(&self, message: &Message) -> Result<(), NotifyError>;
}

/// Checks the settings and creates the channel. No request is sent.
///
/// # Errors
/// [`NotifyError::Permanent`] if a setting is empty or malformed. The error
/// names the channel and the setting, never the value.
pub fn build(config: &ChannelConfig) -> Result<Box<dyn Channel>, NotifyError> {
    if config.name().trim().is_empty() {
        return Err(NotifyError::Permanent("a channel has an empty name".into()));
    }
    Ok(match config {
        ChannelConfig::Telegram {
            name,
            bot_token,
            chat_id,
            api_url,
        } => Box::new(telegram::Telegram::new(name, bot_token, chat_id, api_url)?),
        ChannelConfig::Slack { name, webhook_url } => {
            Box::new(slack::Slack::new(name, webhook_url)?)
        }
        ChannelConfig::Webhook { name, url } => Box::new(webhook::Webhook::new(name, url)?),
    })
}

/// Returns the trimmed value, or an error that names the channel and setting.
fn required<'a>(channel: &str, setting: &str, value: &'a str) -> Result<&'a str, NotifyError> {
    let value = value.trim();
    if value.is_empty() {
        return Err(invalid(channel, setting, "is empty"));
    }
    Ok(value)
}

fn invalid(channel: &str, setting: &str, problem: &str) -> NotifyError {
    NotifyError::Permanent(format!("channel `{channel}`: {setting} {problem}"))
}
