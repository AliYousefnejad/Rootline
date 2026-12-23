//! CI/CD reports deployments here.
use axum::http::{HeaderMap, StatusCode, header};
use loco_rs::prelude::*;
use serde::Serialize;
use sha2::{Digest, Sha256};

use crate::{
    models::{
        deployments::{self, ReportParams},
        projects,
    },
    settings::Settings,
};

#[derive(Serialize)]
struct DeploymentResponse {
    id: i64,
    environment: String,
    commit_sha: String,
    status: String,
}

#[debug_handler]
async fn report(
    State(ctx): State<AppContext>,
    Path(project): Path<String>,
    headers: HeaderMap,
    Json(params): Json<ReportParams>,
) -> Result<Response> {
    let Ok(project) = projects::Model::find_by_name(&ctx.db, &project).await else {
        return unauthorized("unknown project");
    };
    let settings = Settings::from_context(&ctx)?;
    let expected = settings.secret(&project.deploy_token_ref)?;
    let given = headers
        .get(header::AUTHORIZATION)
        .and_then(|v| v.to_str().ok())
        .and_then(|v| v.strip_prefix("Bearer "))
        .unwrap_or_default();
    // Comparing hashes keeps the timing independent of how much of the token was right.
    if Sha256::digest(given) != Sha256::digest(expected) {
        return unauthorized("bad deploy token");
    }
    let saved = deployments::Model::report(&ctx.db, project.id, &params).await?;
    format::render()
        .status(StatusCode::CREATED)
        .json(DeploymentResponse {
            id: saved.id,
            environment: saved.environment,
            commit_sha: saved.commit_sha,
            status: saved.status,
        })
}

pub fn routes() -> Routes {
    Routes::new()
        .prefix("/api/projects")
        .add("/{project}/deployments", post(report))
}
