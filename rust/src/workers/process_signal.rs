//! Signal in, incident out.
use loco_rs::prelude::*;
use rootline_signal::{Signal, fingerprint};
use serde::{Deserialize, Serialize};
use std::time::Duration;

use super::{collect_evidence::CollectEvidence, send_notification::SendNotification};
use crate::{
    models::{
        deployments::{self, CommitGuess, is_full_sha},
        incidents::{self, Outcome},
        projects, signals,
    },
    settings::Settings,
};

pub struct ProcessSignal {
    pub ctx: AppContext,
}

#[derive(Debug, Serialize, Deserialize)]
pub struct ProcessSignalArgs {
    pub signal_id: i64,
}

impl ProcessSignal {
    /// Safe to call twice for the same signal.
    ///
    /// # Errors
    /// When the queue is unavailable.
    pub async fn enqueue(ctx: &AppContext, signal_id: i64) -> Result<()> {
        let key = format!("signal:{signal_id}");
        Self::perform_later_unique(ctx, ProcessSignalArgs { signal_id }, key).await?;
        Ok(())
    }
}

#[async_trait]
impl BackgroundWorker<ProcessSignalArgs> for ProcessSignal {
    fn build(ctx: &AppContext) -> Self {
        Self { ctx: ctx.clone() }
    }

    fn max_retries() -> u32 {
        5
    }

    fn retry_backoff() -> Duration {
        Duration::from_secs(5)
    }

    async fn perform(&self, args: ProcessSignalArgs) -> Result<()> {
        let db = &self.ctx.db;
        let Some(row) = signals::Entity::find_by_id(args.signal_id).one(db).await? else {
            return Ok(()); // deleted by retention
        };
        if row.processed_at.is_some() {
            return Ok(());
        }
        let settings = Settings::from_context(&self.ctx)?;
        let project = projects::Model::find(db, row.project_id).await?;
        let signal = row.signal()?;

        // Git may be slow, so it runs before the transaction, not inside it.
        let commit = find_commit(db, &settings, &project, &row, &signal).await?;
        let without_fix =
            resolved_without_fix(db, &settings, &project, &row, &signal, &commit).await?;

        let outcome = incidents::Model::record(
            db,
            &row,
            &signal,
            &commit,
            without_fix,
            &settings.channel_names(),
        )
        .await?;

        if let Outcome::Opened {
            incident_id,
            notifications,
        } = outcome
        {
            tracing::info!(incident_id, project = project.name, "incident opened");
            // The rows are saved, so if queueing fails here the sweep task picks them up.
            for id in notifications {
                if let Err(err) = SendNotification::enqueue(&self.ctx, id).await {
                    tracing::warn!(notification_id = id, %err, "could not queue notification");
                }
            }
            if let Err(err) = CollectEvidence::enqueue(&self.ctx, incident_id).await {
                tracing::warn!(incident_id, %err, "could not queue evidence");
            }
        }
        Ok(())
    }
}

/// The release named by the event wins. Otherwise the deployment history decides.
async fn find_commit(
    db: &DatabaseConnection,
    settings: &Settings,
    project: &projects::Model,
    row: &signals::Model,
    signal: &Signal,
) -> Result<CommitGuess> {
    if let Some(release) = signal.release.as_deref() {
        if is_full_sha(release) {
            return Ok(CommitGuess::Exact(release.to_ascii_lowercase()));
        }
        // A short SHA or a tag. Only git can translate it. Unknown names are not an error:
        // many tools send version numbers that are not in git at all.
        match settings.mirrors().resolve(&project.name, release).await {
            Ok(Some(sha)) => return Ok(CommitGuess::Exact(sha)),
            Ok(None) => {}
            Err(err) => tracing::debug!(%err, "release is not a known commit"),
        }
    }
    let at = row.occurred_at.with_timezone(&chrono::Utc);
    Ok(deployments::Model::guess_at(db, row.project_id, &row.environment, at).await?)
}

/// The id of the resolved incident whose fix is provably missing from this commit.
async fn resolved_without_fix(
    db: &DatabaseConnection,
    settings: &Settings,
    project: &projects::Model,
    row: &signals::Model,
    signal: &Signal,
    commit: &CommitGuess,
) -> Result<Option<i64>> {
    let Some(sha) = commit.sha() else {
        return Ok(None);
    };
    let previous = incidents::Model::latest_for_key(
        db,
        row.project_id,
        &row.environment,
        &fingerprint(signal),
    )
    .await?;
    let Some(previous) = previous.filter(|p| p.status == "resolved") else {
        return Ok(None);
    };
    let Some(fix) = &previous.fix_commit_sha else {
        return Ok(None);
    };
    match settings.mirrors().contains(&project.name, sha, fix).await {
        Ok(Some(false)) => Ok(Some(previous.id)),
        Ok(_) => Ok(None),
        Err(err) => {
            // When unsure, report a regression: a false alarm is better than silence.
            tracing::warn!(%err, "could not compare commits");
            Ok(None)
        }
    }
}
