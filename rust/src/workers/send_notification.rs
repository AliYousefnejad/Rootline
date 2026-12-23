//! Sends one notification to one channel, so a broken channel cannot hold back the others.
use loco_rs::prelude::*;
use rootline_notify::{Message, NotifyError};
use rootline_signal::suspect_frame;
use serde::{Deserialize, Serialize};
use std::time::Duration;

use crate::{
    models::{incidents, notifications, projects, signals},
    settings::Settings,
};

const MAX_RETRIES: u32 = 6;

pub struct SendNotification {
    pub ctx: AppContext,
}

#[derive(Debug, Serialize, Deserialize)]
pub struct SendNotificationArgs {
    pub notification_id: i64,
}

impl SendNotification {
    /// # Errors
    /// When the queue is unavailable.
    pub async fn enqueue(ctx: &AppContext, notification_id: i64) -> Result<()> {
        let key = format!("notification:{notification_id}");
        Self::perform_later_unique(ctx, SendNotificationArgs { notification_id }, key).await?;
        Ok(())
    }
}

#[async_trait]
impl BackgroundWorker<SendNotificationArgs> for SendNotification {
    fn build(ctx: &AppContext) -> Self {
        Self { ctx: ctx.clone() }
    }

    fn max_retries() -> u32 {
        MAX_RETRIES
    }

    /// Doubles each time: 30 s, 1 min, 2 min, ... about half an hour in total.
    fn retry_backoff() -> Duration {
        Duration::from_secs(30)
    }

    async fn perform(&self, args: SendNotificationArgs) -> Result<()> {
        let db = &self.ctx.db;
        let Some(row) = notifications::Entity::find_by_id(args.notification_id)
            .one(db)
            .await?
        else {
            return Ok(());
        };
        if row.status != "pending" {
            return Ok(());
        }
        let settings = Settings::from_context(&self.ctx)?;
        let Some(channel) = settings.channel(&row.channel)? else {
            row.into_active_model()
                .attempt_failed(db, "this channel is no longer configured", true)
                .await?;
            return Ok(());
        };
        let message = build_message(db, &settings, &row).await?;

        match channel.send(&message).await {
            Ok(()) => {
                row.into_active_model().sent(db).await?;
                Ok(())
            }
            Err(err) => {
                let last_try = row.attempts >= i32::try_from(MAX_RETRIES).unwrap_or(i32::MAX);
                let give_up = last_try || matches!(err, NotifyError::Permanent(_));
                tracing::warn!(notification_id = row.id, channel = row.channel, %err, give_up, "notification failed");
                row.into_active_model()
                    .attempt_failed(db, &err.to_string(), give_up)
                    .await?;
                // An error tells the queue to try again later.
                if give_up {
                    Ok(())
                } else {
                    Err(Error::string(&err.to_string()))
                }
            }
        }
    }
}

async fn build_message(
    db: &DatabaseConnection,
    settings: &Settings,
    row: &notifications::Model,
) -> Result<Message> {
    let incident = incidents::Model::find(db, row.incident_id).await?;
    let project = projects::Model::find(db, incident.project_id).await?;
    let latest = signals::Model::latest_for(db, incident.id).await?;
    let location = latest
        .as_ref()
        .and_then(|s| s.signal().ok())
        .and_then(|signal| {
            suspect_frame(&signal).map(|f| match f.line {
                Some(line) => format!("{}:{line}", f.file),
                None => f.file.clone(),
            })
        });
    Ok(Message {
        reason: row.reason.clone(),
        project: project.name,
        environment: incident.environment,
        title: incident.title,
        location,
        commit: latest.and_then(|s| s.commit_sha),
        url: format!(
            "{}/incidents/{}",
            settings.base_url.trim_end_matches('/'),
            incident.id
        ),
    })
}
