//! Turns an error report from any observability tool into one common [`Signal`].
//!
//! Start at [`connector`]: verify the delivery, parse it, then group it by [`fingerprint`].
mod fingerprint;
mod mask;
mod sentry;

pub use fingerprint::fingerprint;
pub use mask::mask;
pub use sentry::Sentry;

use chrono::{DateTime, Utc};
use http::HeaderMap;
use serde::{Deserialize, Serialize};

/// One line of a stack trace.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Frame {
    pub file: String,
    pub function: Option<String>,
    pub line: Option<u32>,
    pub in_app: bool,
}

/// One error occurrence, independent of the tool that reported it. Already masked.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Signal {
    /// Unique per source, so a repeated delivery is counted once.
    pub external_id: String,
    pub environment: String,
    /// Whatever the tool calls the release. May or may not be a commit SHA.
    pub release: Option<String>,
    pub exception_type: String,
    pub title: String,
    /// Most recent call first.
    pub frames: Vec<Frame>,
    pub occurred_at: DateTime<Utc>,
    /// Link back to the tool.
    pub url: Option<String>,
}

#[derive(Debug, thiserror::Error)]
pub enum SignalError {
    #[error("missing or invalid signature")]
    Unauthorized,
    #[error("invalid payload: {0}")]
    Invalid(String),
}

/// Implement this to support a new tool, then add it to [`connector`].
pub trait Connector: Send + Sync {
    /// Name used in the webhook URL and stored as the signal source.
    fn name(&self) -> &'static str;
    /// Checks that `body` (raw bytes) was signed with `secret`. An empty secret is always rejected.
    fn verify(&self, headers: &HeaderMap, body: &[u8], secret: &str) -> Result<(), SignalError>;
    /// `Ok(None)` means a valid delivery that is not an error event and can be ignored.
    fn parse(&self, headers: &HeaderMap, body: &[u8]) -> Result<Option<Signal>, SignalError>;
}

/// Looks up a connector by name.
#[must_use]
pub fn connector(name: &str) -> Option<&'static dyn Connector> {
    const CONNECTORS: &[&dyn Connector] = &[&Sentry];
    CONNECTORS.iter().copied().find(|c| c.name() == name)
}

/// The frame most likely to matter: first `in_app` frame, else the first frame.
#[must_use]
pub fn suspect_frame(signal: &Signal) -> Option<&Frame> {
    signal
        .frames
        .iter()
        .find(|f| f.in_app)
        .or_else(|| signal.frames.first())
}

#[cfg(test)]
mod tests {
    use super::connector;

    #[test]
    fn looks_up_connectors_by_name() {
        assert_eq!(connector("sentry").map(|c| c.name()), Some("sentry"));
        assert!(connector("unknown").is_none());
    }
}
