//! Finds the suspect code of an incident in the project's repository.
use loco_rs::prelude::*;
use rootline_git::{GitError, Mirrors};
use rootline_signal::suspect_frame;
use serde::{Deserialize, Serialize};
use std::time::Duration;

use crate::{
    models::{
        incidents::{self, Evidence, Place},
        projects, signals,
    },
    settings::Settings,
};

const CONTEXT_LINES: u32 = 6;
const RECENT_COMMITS: u32 = 5;

pub struct CollectEvidence {
    pub ctx: AppContext,
}

#[derive(Debug, Serialize, Deserialize)]
pub struct CollectEvidenceArgs {
    pub incident_id: i64,
}

impl CollectEvidence {
    /// # Errors
    /// When the queue is unavailable.
    pub async fn enqueue(ctx: &AppContext, incident_id: i64) -> Result<()> {
        let key = format!("incident:{incident_id}");
        Self::perform_later_unique(ctx, CollectEvidenceArgs { incident_id }, key).await?;
        Ok(())
    }
}

#[async_trait]
impl BackgroundWorker<CollectEvidenceArgs> for CollectEvidence {
    fn build(ctx: &AppContext) -> Self {
        Self { ctx: ctx.clone() }
    }

    fn max_retries() -> u32 {
        4
    }

    fn retry_backoff() -> Duration {
        Duration::from_secs(30)
    }

    async fn perform(&self, args: CollectEvidenceArgs) -> Result<()> {
        let db = &self.ctx.db;
        let incident = incidents::Model::find(db, args.incident_id).await?;
        let Some(row) = signals::Model::latest_for(db, incident.id).await? else {
            return Ok(());
        };
        let project = projects::Model::find(db, incident.project_id).await?;
        let settings = Settings::from_context(&self.ctx)?;

        let result = collect(&settings, &project, &row).await;
        let evidence = match &result {
            Ok(evidence) => evidence.clone(),
            Err(err) => {
                tracing::warn!(incident_id = incident.id, %err, "could not collect evidence");
                Evidence {
                    note: Some("The repository could not be read. See the worker log.".into()),
                    places: vec![],
                }
            }
        };
        incident
            .into_active_model()
            .with_evidence(db, &evidence)
            .await?;
        result.map(|_| ())
    }
}

async fn collect(
    settings: &Settings,
    project: &projects::Model,
    row: &signals::Model,
) -> Result<Evidence> {
    let candidates: Vec<String> = serde_json::from_value(row.commit_candidates.clone())?;
    if candidates.is_empty() {
        return Ok(Evidence {
            note: Some("The deployed commit is unknown. Report deployments, or send the commit SHA as the release.".into()),
            places: vec![],
        });
    }
    let mirrors = settings.mirrors();
    let credential = settings.git_credential(project)?;
    mirrors
        .sync(&project.name, &project.repo_url, credential.as_ref())
        .await
        .map_err(|e| Error::string(&e.to_string()))?;

    let signal = row.signal()?;
    let frame = suspect_frame(&signal);
    let mut evidence = Evidence::default();
    if frame.is_none() {
        evidence.note = Some("The error has no stack trace.".into());
    }
    for sha in candidates {
        let place = look_at(&mirrors, project, &sha, frame)
            .await
            .map_err(|e| Error::string(&e.to_string()))?;
        if let Some(place) = place {
            if place.path.is_none() && frame.is_some() {
                evidence.note =
                    Some("The file from the stack trace was not found in the repository.".into());
            }
            evidence.places.push(place);
        } else {
            evidence.note = Some(format!(
                "Commit {} is not in the repository.",
                &sha[..sha.len().min(10)]
            ));
        }
    }
    Ok(evidence)
}

async fn look_at(
    mirrors: &Mirrors,
    project: &projects::Model,
    sha: &str,
    frame: Option<&rootline_signal::Frame>,
) -> std::result::Result<Option<Place>, GitError> {
    let key = &project.name;
    if mirrors.resolve(key, sha).await?.is_none() {
        return Ok(None);
    }
    let host = project.host();
    let mut place = Place {
        commit: sha.into(),
        commit_url: host.commit_url(&project.repo_url, sha),
        ..Default::default()
    };
    let Some(frame) = frame else {
        return Ok(Some(place));
    };
    let Some(path) = mirrors.find_path(key, sha, &frame.file).await? else {
        return Ok(Some(place));
    };
    if let Some(line) = frame.line {
        place.code = mirrors.lines(key, sha, &path, line, CONTEXT_LINES).await?;
        place.line_url = host.line_url(&project.repo_url, sha, &path, line);
    }
    place.line = frame.line;
    place.recent_commits = mirrors
        .recent_commits(key, sha, &path, RECENT_COMMITS)
        .await?;
    place.path = Some(path);
    Ok(Some(place))
}
