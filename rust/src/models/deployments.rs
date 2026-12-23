use chrono::{DateTime, Utc};
use loco_rs::prelude::*;
use serde::Deserialize;

pub use super::_entities::deployments::{self, ActiveModel, Entity, Model};

impl ActiveModelBehavior for ActiveModel {}

/// How sure we are about the commit an error came from.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum CommitGuess {
    /// The event itself named the commit.
    Exact(String),
    /// Exactly one deployment was live at that moment.
    Inferred(String),
    /// The error fell inside a deploy window: old and new code were both running.
    Ambiguous(Vec<String>),
    Unknown,
}

impl CommitGuess {
    #[must_use]
    pub const fn confidence(&self) -> &'static str {
        match self {
            Self::Exact(_) => "exact",
            Self::Inferred(_) => "inferred",
            Self::Ambiguous(_) => "ambiguous",
            Self::Unknown => "unknown",
        }
    }

    /// The commit, only when there is a single answer.
    #[must_use]
    pub fn sha(&self) -> Option<&str> {
        match self {
            Self::Exact(sha) | Self::Inferred(sha) => Some(sha),
            Self::Ambiguous(_) | Self::Unknown => None,
        }
    }

    #[must_use]
    pub fn candidates(&self) -> Vec<String> {
        match self {
            Self::Exact(sha) | Self::Inferred(sha) => vec![sha.clone()],
            Self::Ambiguous(shas) => shas.clone(),
            Self::Unknown => vec![],
        }
    }
}

/// Decides which commit was running at `at`, from one environment's deployments.
#[must_use]
pub fn guess_commit(deployments: &[Model], at: DateTime<Utc>) -> CommitGuess {
    let finished_before = |d: &&Model| d.finished_at.is_some_and(|f| f <= at);
    let live = deployments
        .iter()
        .filter(|d| d.status == "succeeded")
        .filter(finished_before)
        .max_by_key(|d| (d.finished_at, d.id));

    let mut shas: Vec<String> = live.iter().map(|d| d.commit_sha.clone()).collect();
    for deploy in deployments {
        let running = deploy.started_at <= at
            && match deploy.finished_at {
                Some(finished) => finished > at,
                // Never reported as finished. A later successful deploy proves it is over.
                None => live.is_none_or(|l| l.finished_at < Some(deploy.started_at)),
            };
        if running && !shas.contains(&deploy.commit_sha) {
            shas.push(deploy.commit_sha.clone());
        }
    }
    match (live, shas.len()) {
        (_, 0) => CommitGuess::Unknown,
        (Some(_), 1) => CommitGuess::Inferred(shas.remove(0)),
        _ => CommitGuess::Ambiguous(shas),
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum DeployStatus {
    Started,
    Succeeded,
    Failed,
}

#[derive(Debug, Deserialize)]
pub struct ReportParams {
    pub environment: String,
    pub commit_sha: String,
    pub status: DeployStatus,
}

impl Model {
    /// Records what CI/CD reports. `succeeded` or `failed` closes the matching `started` row,
    /// or stands alone when the pipeline only reports the end.
    ///
    /// # Errors
    /// When the input is invalid or the database fails.
    pub async fn report(
        db: &DatabaseConnection,
        project_id: i64,
        params: &ReportParams,
    ) -> Result<Self> {
        let sha = params.commit_sha.trim().to_ascii_lowercase();
        if !is_full_sha(&sha) {
            return Err(Error::BadRequest(
                "commit_sha must be the full commit SHA".into(),
            ));
        }
        let environment = params.environment.trim();
        if environment.is_empty() || environment.len() > 100 {
            return Err(Error::BadRequest(
                "environment must have 1 to 100 characters".into(),
            ));
        }
        let now = Utc::now();
        let (status, finished_at) = match params.status {
            DeployStatus::Started => ("started", None),
            DeployStatus::Succeeded => ("succeeded", Some(now.into())),
            DeployStatus::Failed => ("failed", Some(now.into())),
        };
        if finished_at.is_some() {
            let open = Entity::find()
                .filter(deployments::Column::ProjectId.eq(project_id))
                .filter(deployments::Column::Environment.eq(environment))
                .filter(deployments::Column::CommitSha.eq(&sha))
                .filter(deployments::Column::Status.eq("started"))
                .order_by_desc(deployments::Column::Id)
                .one(db)
                .await?;
            if let Some(open) = open {
                let mut open = open.into_active_model();
                open.status = Set(status.into());
                open.finished_at = Set(finished_at);
                return Ok(open.update(db).await?);
            }
        }
        Ok(ActiveModel {
            project_id: Set(project_id),
            environment: Set(environment.into()),
            commit_sha: Set(sha),
            status: Set(status.into()),
            started_at: Set(now.into()),
            finished_at: Set(finished_at),
            ..Default::default()
        }
        .insert(db)
        .await?)
    }

    /// # Errors
    /// When the database fails.
    pub async fn guess_at(
        db: &DatabaseConnection,
        project_id: i64,
        environment: &str,
        at: DateTime<Utc>,
    ) -> ModelResult<CommitGuess> {
        // The newest 50 before `at` are far more than one deploy window needs.
        let recent = Entity::find()
            .filter(deployments::Column::ProjectId.eq(project_id))
            .filter(deployments::Column::Environment.eq(environment))
            .filter(deployments::Column::StartedAt.lte(at))
            .order_by_desc(deployments::Column::StartedAt)
            .limit(50)
            .all(db)
            .await?;
        Ok(guess_commit(&recent, at))
    }
}

/// SHA-1 repositories use 40 hex characters, SHA-256 repositories 64.
#[must_use]
pub fn is_full_sha(value: &str) -> bool {
    matches!(value.len(), 40 | 64) && value.bytes().all(|b| b.is_ascii_hexdigit())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn time(minute: i64) -> DateTime<Utc> {
        DateTime::from_timestamp(1_800_000_000 + minute * 60, 0).unwrap()
    }

    fn deploy(id: i64, sha: &str, started: i64, finished: Option<i64>, status: &str) -> Model {
        Model {
            id,
            project_id: 1,
            environment: "production".into(),
            commit_sha: sha.into(),
            status: status.into(),
            started_at: time(started).into(),
            finished_at: finished.map(|m| time(m).into()),
        }
    }

    #[test]
    fn unknown_without_deployments() {
        assert_eq!(guess_commit(&[], time(5)), CommitGuess::Unknown);
    }

    #[test]
    fn inferred_when_one_is_live() {
        let d = [
            deploy(1, "old", 0, Some(1), "succeeded"),
            deploy(2, "new", 10, Some(12), "succeeded"),
        ];
        assert_eq!(
            guess_commit(&d, time(5)),
            CommitGuess::Inferred("old".into())
        );
        assert_eq!(
            guess_commit(&d, time(12)),
            CommitGuess::Inferred("new".into())
        );
    }

    #[test]
    fn ambiguous_inside_a_deploy_window() {
        let d = [
            deploy(1, "old", 0, Some(1), "succeeded"),
            deploy(2, "new", 10, Some(12), "succeeded"),
        ];
        assert_eq!(
            guess_commit(&d, time(11)),
            CommitGuess::Ambiguous(vec!["old".into(), "new".into()])
        );
        let unfinished = [d[0].clone(), deploy(2, "new", 10, None, "started")];
        assert_eq!(
            guess_commit(&unfinished, time(500)),
            CommitGuess::Ambiguous(vec!["old".into(), "new".into()])
        );
    }

    #[test]
    fn failed_deploy_leaves_the_old_code_live() {
        let d = [
            deploy(1, "old", 0, Some(1), "succeeded"),
            deploy(2, "bad", 10, Some(12), "failed"),
        ];
        assert_eq!(
            guess_commit(&d, time(13)),
            CommitGuess::Inferred("old".into())
        );
    }

    #[test]
    fn rollback_is_just_a_newer_deployment() {
        let d = [
            deploy(1, "old", 0, Some(1), "succeeded"),
            deploy(2, "new", 10, Some(12), "succeeded"),
            deploy(3, "old", 20, Some(21), "succeeded"),
        ];
        assert_eq!(
            guess_commit(&d, time(30)),
            CommitGuess::Inferred("old".into())
        );
    }

    #[test]
    fn a_lost_finish_report_ends_with_the_next_deploy() {
        let d = [
            deploy(1, "old", 0, Some(1), "succeeded"),
            deploy(2, "lost", 10, None, "started"),
            deploy(3, "new", 20, Some(21), "succeeded"),
        ];
        assert_eq!(
            guess_commit(&d, time(30)),
            CommitGuess::Inferred("new".into())
        );
    }

    #[test]
    fn first_ever_deploy_is_ambiguous_while_running() {
        let d = [deploy(1, "first", 0, None, "started")];
        assert_eq!(
            guess_commit(&d, time(1)),
            CommitGuess::Ambiguous(vec!["first".into()])
        );
    }
}
