//! The `settings:` block of `config/<env>.yaml`, typed.
use loco_rs::prelude::*;
use rootline_git::{Credential, Mirrors};
use rootline_notify::{Channel, ChannelConfig};
use serde::Deserialize;
use std::collections::{HashMap, HashSet};

use crate::models::projects;

#[derive(Clone, Deserialize)]
pub struct Settings {
    /// Public address of Rootline, used for links in notifications.
    pub base_url: String,
    /// Where repository mirrors are kept.
    pub git_dir: String,
    /// Allow repositories on the local disk. Only for development and tests.
    #[serde(default)]
    pub allow_local_repos: bool,
    /// Processed signals older than this are deleted. Incidents and their counts stay.
    #[serde(default = "default_retention")]
    pub signal_retention_days: u32,
    /// Named secrets. Projects store only the name, never the value.
    #[serde(default)]
    pub secrets: HashMap<String, String>,
    #[serde(default)]
    pub notifications: Vec<ChannelConfig>,
}

const fn default_retention() -> u32 {
    90
}

impl Settings {
    /// # Errors
    /// When `settings:` does not match this struct.
    pub fn from_context(ctx: &AppContext) -> Result<Self> {
        ctx.config.settings::<Self>()
    }

    /// Called at startup, so a mistake in the config is found before the first error arrives.
    ///
    /// # Errors
    /// When a channel is incomplete or two channels share a name.
    pub fn validate(&self) -> Result<()> {
        let mut names = HashSet::new();
        for config in &self.notifications {
            rootline_notify::build(config).map_err(|e| Error::string(&e.to_string()))?;
            if !names.insert(config.name()) {
                return Err(Error::string(&format!(
                    "two notification channels are named `{}`",
                    config.name()
                )));
            }
        }
        Ok(())
    }

    /// # Errors
    /// When the secret is not configured or empty.
    pub fn secret(&self, name: &str) -> Result<&str> {
        self.secrets
            .get(name)
            .map(String::as_str)
            .filter(|value| !value.is_empty())
            .ok_or_else(|| {
                Error::string(&format!("secret `{name}` is not set in settings.secrets"))
            })
    }

    #[must_use]
    pub fn mirrors(&self) -> Mirrors {
        let mirrors = Mirrors::new(&self.git_dir);
        if self.allow_local_repos {
            mirrors.allow_local()
        } else {
            mirrors
        }
    }

    /// # Errors
    /// When the project names a credential that is not configured.
    pub fn git_credential(&self, project: &projects::Model) -> Result<Option<Credential>> {
        let Some(name) = &project.git_credential_ref else {
            return Ok(None);
        };
        Ok(Some(Credential {
            // GitHub and GitLab both accept any non-empty name next to an access token.
            username: project
                .git_username
                .clone()
                .unwrap_or_else(|| "oauth2".into()),
            token: self.secret(name)?.to_string(),
        }))
    }

    #[must_use]
    pub fn channel_names(&self) -> Vec<String> {
        self.notifications
            .iter()
            .map(|c| c.name().to_string())
            .collect()
    }

    /// `None` when the channel was removed from the config.
    ///
    /// # Errors
    /// When the channel is incomplete.
    pub fn channel(&self, name: &str) -> Result<Option<Box<dyn Channel>>> {
        self.notifications
            .iter()
            .find(|c| c.name() == name)
            .map(|c| rootline_notify::build(c).map_err(|e| Error::string(&e.to_string())))
            .transpose()
    }
}
