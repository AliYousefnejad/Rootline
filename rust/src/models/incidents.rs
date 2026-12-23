use chrono::Utc;
use loco_rs::prelude::*;
use rootline_git::{CodeLine, Commit};
use rootline_signal::{Signal, fingerprint};
use sea_orm::{DbBackend, Statement, TransactionTrait};
use serde::{Deserialize, Serialize};

use super::{deployments::CommitGuess, notifications, signals};

pub use super::_entities::incidents::{self, ActiveModel, Entity, Model};

impl ActiveModelBehavior for ActiveModel {}

/// What the code looked like where the error happened. A suspicion, not a proof.
#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct Evidence {
    /// Why something is missing, in words for the reader.
    pub note: Option<String>,
    /// One entry per possible commit. More than one when the commit is ambiguous.
    pub places: Vec<Place>,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct Place {
    pub commit: String,
    pub commit_url: Option<String>,
    pub path: Option<String>,
    pub line: Option<u32>,
    pub line_url: Option<String>,
    pub code: Vec<CodeLine>,
    /// Latest commits that touched the file, newest first.
    pub recent_commits: Vec<Commit>,
}

/// What happened to a processed signal.
#[derive(Debug, PartialEq, Eq)]
pub enum Outcome {
    /// Another worker already handled it.
    AlreadyProcessed,
    /// Counted on an existing incident.
    Counted(i64),
    /// A new incident, with the notifications to send.
    Opened {
        incident_id: i64,
        notifications: Vec<i64>,
    },
}

impl Model {
    /// # Errors
    /// `EntityNotFound` when there is no such incident.
    pub async fn find(db: &DatabaseConnection, id: i64) -> ModelResult<Self> {
        Entity::find_by_id(id)
            .one(db)
            .await?
            .ok_or(ModelError::EntityNotFound)
    }

    /// The newest incident for the same bug, open or resolved.
    ///
    /// # Errors
    /// When the database fails.
    pub async fn latest_for_key<C: ConnectionTrait>(
        db: &C,
        project_id: i64,
        environment: &str,
        fingerprint: &str,
    ) -> ModelResult<Option<Self>> {
        Ok(Entity::find()
            .filter(incidents::Column::ProjectId.eq(project_id))
            .filter(incidents::Column::Environment.eq(environment))
            .filter(incidents::Column::Fingerprint.eq(fingerprint))
            .order_by_desc(incidents::Column::Id)
            .one(db)
            .await?)
    }

    /// Counts a signal on the right incident, opening one if needed. All in one transaction, so a
    /// crash can neither lose nor double-count it.
    ///
    /// `without_fix` names a resolved incident whose fix is known to be missing from the commit
    /// this signal came from: old code is still running, so it is not a regression.
    ///
    /// # Errors
    /// When the database fails.
    pub async fn record(
        db: &DatabaseConnection,
        row: &signals::Model,
        signal: &Signal,
        commit: &CommitGuess,
        without_fix: Option<i64>,
        channels: &[String],
    ) -> ModelResult<Outcome> {
        let txn = db.begin().await?;
        let locked = signals::Entity::find_by_id(row.id)
            .lock_exclusive()
            .one(&txn)
            .await?;
        if locked.is_none_or(|s| s.processed_at.is_some()) {
            return Ok(Outcome::AlreadyProcessed);
        }

        let fingerprint = fingerprint(signal);
        let previous =
            Self::latest_for_key(&txn, row.project_id, &row.environment, &fingerprint).await?;
        let belongs_to_resolved = previous.as_ref().filter(|p| {
            p.status == "resolved"
                // The error happened before the incident was resolved, it only arrived late.
                && (without_fix == Some(p.id) || p.resolved_at.is_some_and(|r| row.occurred_at <= r))
        });

        // The common case, a plain repeat, is only an UPDATE. The upsert below would also be
        // correct, but PostgreSQL uses up an id on every attempt, so ids would jump by thousands.
        let counted_on =
            match belongs_to_resolved.or(previous.as_ref().filter(|p| p.status == "open")) {
                Some(p) if count_on(&txn, p, row).await? => Some(p.id),
                _ => None,
            };

        let (incident_id, opened) = if let Some(id) = counted_on {
            (id, false)
        } else {
            // If `previous` was open above, someone resolved it just now.
            let regression_of = previous.as_ref().map(|p| p.id);
            open_or_count(&txn, row, &fingerprint, &signal.title, regression_of).await?
        };

        let mut processed = row.clone().into_active_model();
        processed.incident_id = Set(Some(incident_id));
        processed.commit_sha = Set(commit.sha().map(Into::into));
        processed.commit_confidence = Set(Some(commit.confidence().into()));
        processed.commit_candidates = Set(serde_json::json!(commit.candidates()));
        processed.processed_at = Set(Some(Utc::now().into()));
        processed.update(&txn).await?;

        let mut notifications = vec![];
        if opened {
            let regression = Entity::find_by_id(incident_id)
                .one(&txn)
                .await?
                .is_some_and(|i| i.regression_of.is_some());
            for channel in channels {
                let row = notifications::ActiveModel {
                    incident_id: Set(incident_id),
                    channel: Set(channel.clone()),
                    reason: Set(if regression { "regression" } else { "new" }.into()),
                    ..Default::default()
                };
                notifications.push(row.insert(&txn).await?.id);
            }
        }
        txn.commit().await?;
        Ok(if opened {
            Outcome::Opened {
                incident_id,
                notifications,
            }
        } else {
            Outcome::Counted(incident_id)
        })
    }

    /// # Errors
    /// When the stored evidence cannot be read.
    pub fn evidence(&self) -> Result<Option<Evidence>> {
        Ok(self
            .evidence
            .clone()
            .map(serde_json::from_value)
            .transpose()?)
    }
}

/// The single statement that turns thousands of parallel errors into one row with a count.
/// Returns the incident id and whether this call created it.
async fn open_or_count<C: ConnectionTrait>(
    db: &C,
    row: &signals::Model,
    fingerprint: &str,
    title: &str,
    regression_of: Option<i64>,
) -> ModelResult<(i64, bool)> {
    let result = db
        .query_one_raw(Statement::from_sql_and_values(
            DbBackend::Postgres,
            // `xmax = 0` is true only for a freshly inserted row.
            r"INSERT INTO incidents
                (project_id, environment, fingerprint, title, first_seen, last_seen, regression_of)
              VALUES ($1, $2, $3, $4, $5, $5, $6)
              ON CONFLICT (project_id, environment, fingerprint) WHERE status = 'open'
              DO UPDATE SET count = incidents.count + 1,
                            first_seen = LEAST(incidents.first_seen, EXCLUDED.first_seen),
                            last_seen = GREATEST(incidents.last_seen, EXCLUDED.last_seen)
              RETURNING id, (xmax = 0) AS opened",
            [
                row.project_id.into(),
                row.environment.clone().into(),
                fingerprint.into(),
                title.into(),
                row.occurred_at.into(),
                regression_of.into(),
            ],
        ))
        .await?
        .ok_or_else(|| ModelError::msg("upsert returned no row"))?;
    Ok((result.try_get("", "id")?, result.try_get("", "opened")?))
}

/// Returns false when the incident changed its status in the meantime.
async fn count_on<C: ConnectionTrait>(
    db: &C,
    incident: &Model,
    row: &signals::Model,
) -> ModelResult<bool> {
    let result = db
        .execute_raw(Statement::from_sql_and_values(
            DbBackend::Postgres,
            r"UPDATE incidents SET count = count + 1,
                     first_seen = LEAST(first_seen, $2), last_seen = GREATEST(last_seen, $2)
              WHERE id = $1 AND status = $3",
            [
                incident.id.into(),
                row.occurred_at.into(),
                incident.status.clone().into(),
            ],
        ))
        .await?;
    Ok(result.rows_affected() == 1)
}

impl ActiveModel {
    /// `fix_commit_sha` lets Rootline tell a failed fix from old code that is still running.
    ///
    /// # Errors
    /// When the database fails.
    pub async fn resolve(
        mut self,
        db: &DatabaseConnection,
        fix_commit_sha: Option<String>,
    ) -> ModelResult<Model> {
        self.status = Set("resolved".into());
        self.resolved_at = Set(Some(Utc::now().into()));
        self.fix_commit_sha = Set(fix_commit_sha);
        Ok(self.update(db).await?)
    }

    /// # Errors
    /// When the database fails.
    pub async fn with_evidence(
        mut self,
        db: &DatabaseConnection,
        evidence: &Evidence,
    ) -> ModelResult<Model> {
        let value = serde_json::to_value(evidence).map_err(|e| ModelError::Any(e.into()))?;
        self.evidence = Set(Some(value));
        Ok(self.update(db).await?)
    }
}
