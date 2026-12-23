//! Reads code from any git server through the `git` command line.
//!
//! [`Mirrors`] keeps bare mirror clones on disk and answers questions about them.
//! [`GitHost`] builds web links for the hosts Rootline knows.
//! See the crate README for the safety rules every command follows.
use chrono::{DateTime, Utc};
use serde::{Deserialize, Serialize};
use std::fmt;
use std::path::PathBuf;

mod command;
mod host;
mod mirrors;
mod remote;
mod validate;

#[derive(Debug, thiserror::Error)]
pub enum GitError {
    #[error("invalid input: {0}")]
    Invalid(&'static str),
    #[error("git failed: {0}")]
    Failed(String),
    #[error("git timed out")]
    Timeout,
    #[error(transparent)]
    Io(#[from] std::io::Error),
}
pub type Result<T> = std::result::Result<T, GitError>;

/// Read-only HTTPS credential. SSH uses the keys of the user running Rootline.
#[derive(Clone)]
pub struct Credential {
    pub username: String,
    pub token: String,
}

impl fmt::Debug for Credential {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Credential")
            .field("username", &self.username)
            .field("token", &"[redacted]")
            .finish()
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CodeLine {
    pub number: u32,
    pub text: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Commit {
    pub sha: String,
    pub author: String,
    /// When the commit was applied (committer date), which is the order git lists them in.
    pub date: DateTime<Utc>,
    pub subject: String,
}

/// Bare mirrors of project repositories, one folder per key, under `root`.
#[derive(Debug, Clone)]
pub struct Mirrors {
    pub root: PathBuf,
    allow_local: bool,
}

/// Which web links to build. `Plain` has none.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum GitHost {
    Github,
    Gitlab,
    Plain,
}
