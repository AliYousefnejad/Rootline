//! The web pages.
use axum::http::StatusCode;
use loco_rs::prelude::*;
use sea_orm::QuerySelect;
use serde::{Deserialize, Serialize};
use std::collections::HashMap;

use crate::{
    models::{
        incidents::{self, Evidence},
        notifications, projects, signals, users,
    },
    settings::Settings,
};

const PAGE: u64 = 100;

#[derive(Deserialize)]
struct ListParams {
    status: Option<String>,
}

#[derive(Serialize)]
struct Row {
    id: i64,
    project: String,
    environment: String,
    title: String,
    count: i64,
    regression: bool,
    last_seen: String,
}

#[derive(Serialize)]
struct NotificationView {
    channel: String,
    status: String,
    error: Option<String>,
}

fn when(at: DateTimeWithTimeZone) -> String {
    at.with_timezone(&chrono::Utc)
        .format("%Y-%m-%d %H:%M UTC")
        .to_string()
}

#[debug_handler]
async fn list(
    _user: CurrentUser<users::Model>,
    ViewEngine(v): ViewEngine<TeraView>,
    State(ctx): State<AppContext>,
    Query(params): Query<ListParams>,
) -> Result<Response> {
    let status = if params.status.as_deref() == Some("resolved") {
        "resolved"
    } else {
        "open"
    };
    let names: HashMap<i64, String> = projects::Entity::find()
        .all(&ctx.db)
        .await?
        .into_iter()
        .map(|p| (p.id, p.name))
        .collect();
    let rows: Vec<Row> = incidents::Entity::find()
        .filter(incidents::incidents::Column::Status.eq(status))
        .order_by_desc(incidents::incidents::Column::LastSeen)
        .limit(PAGE)
        .all(&ctx.db)
        .await?
        .into_iter()
        .map(|i| Row {
            id: i.id,
            project: names.get(&i.project_id).cloned().unwrap_or_default(),
            environment: i.environment,
            title: i.title,
            count: i.count,
            regression: i.regression_of.is_some(),
            last_seen: when(i.last_seen),
        })
        .collect();
    format::render().view(
        &v,
        "incidents.html",
        data!({ "status": status, "rows": rows, "limit": PAGE }),
    )
}

async fn render(
    v: &TeraView,
    ctx: &AppContext,
    incident: incidents::Model,
    error: Option<&str>,
) -> Result<Response> {
    let project = projects::Model::find(&ctx.db, incident.project_id).await?;
    let latest = signals::Model::latest_for(&ctx.db, incident.id).await?;
    let signal = latest.as_ref().map(signals::Model::signal).transpose()?;
    let notifications: Vec<NotificationView> =
        notifications::Model::for_incident(&ctx.db, incident.id)
            .await?
            .into_iter()
            .map(|n| NotificationView {
                channel: n.channel,
                status: n.status,
                error: n.last_error,
            })
            .collect();
    let evidence: Option<Evidence> = incident.evidence()?;
    let status = if error.is_some() {
        StatusCode::BAD_REQUEST
    } else {
        StatusCode::OK
    };
    format::render().status(status).view(
        v,
        "incident.html",
        data!({
            "id": incident.id,
            "project": project.name,
            "environment": incident.environment,
            "title": incident.title,
            "open": incident.status == "open",
            "count": incident.count,
            "first_seen": when(incident.first_seen),
            "last_seen": when(incident.last_seen),
            "resolved_at": incident.resolved_at.map(when),
            "fix_commit": incident.fix_commit_sha,
            "regression_of": incident.regression_of,
            "confidence": latest.as_ref().and_then(|s| s.commit_confidence.clone()),
            "signal": signal,
            "evidence": evidence,
            "notifications": notifications,
            "error": error,
        }),
    )
}

#[debug_handler]
async fn show(
    _user: CurrentUser<users::Model>,
    ViewEngine(v): ViewEngine<TeraView>,
    State(ctx): State<AppContext>,
    Path(id): Path<i64>,
) -> Result<Response> {
    let incident = incidents::Model::find(&ctx.db, id).await?;
    render(&v, &ctx, incident, None).await
}

#[derive(Deserialize)]
struct ResolveParams {
    #[serde(default)]
    fix_commit: String,
}

#[debug_handler]
async fn resolve(
    _user: CurrentUser<users::Model>,
    ViewEngine(v): ViewEngine<TeraView>,
    State(ctx): State<AppContext>,
    Path(id): Path<i64>,
    Form(params): Form<ResolveParams>,
) -> Result<Response> {
    let incident = incidents::Model::find(&ctx.db, id).await?;
    if incident.status == "open" {
        let wanted = params.fix_commit.trim();
        let fix = if wanted.is_empty() {
            None
        } else {
            match find_fix(&ctx, &incident, wanted).await? {
                Some(sha) => Some(sha),
                None => {
                    return render(
                        &v,
                        &ctx,
                        incident,
                        Some("That commit was not found in the repository."),
                    )
                    .await;
                }
            }
        };
        incident.into_active_model().resolve(&ctx.db, fix).await?;
    }
    format::redirect(&format!("/incidents/{id}"))
}

/// Full SHA of the fix. Fetches first if the commit is new.
async fn find_fix(
    ctx: &AppContext,
    incident: &incidents::Model,
    wanted: &str,
) -> Result<Option<String>> {
    let settings = Settings::from_context(ctx)?;
    let project = projects::Model::find(&ctx.db, incident.project_id).await?;
    let mirrors = settings.mirrors();
    if let Ok(Some(sha)) = mirrors.resolve(&project.name, wanted).await {
        return Ok(Some(sha));
    }
    let credential = settings.git_credential(&project)?;
    if let Err(err) = mirrors
        .sync(&project.name, &project.repo_url, credential.as_ref())
        .await
    {
        tracing::warn!(project = project.name, %err, "could not fetch the repository");
        return Ok(None);
    }
    Ok(mirrors.resolve(&project.name, wanted).await.unwrap_or(None))
}

pub fn routes() -> Routes {
    Routes::new()
        .add("/", get(list))
        .add("/incidents/{id}", get(show))
        .add("/incidents/{id}/resolve", post(resolve))
}
