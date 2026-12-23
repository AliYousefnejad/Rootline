//! Receives webhooks. Does as little as possible: Sentry expects an answer within one second.
use axum::{
    body::Bytes,
    http::{HeaderMap, StatusCode},
};
use loco_rs::prelude::*;
use rootline_signal::SignalError;

use crate::{
    models::{projects, signals},
    settings::Settings,
    workers::process_signal::ProcessSignal,
};

#[debug_handler]
async fn receive(
    State(ctx): State<AppContext>,
    Path((source, project)): Path<(String, String)>,
    headers: HeaderMap,
    body: Bytes,
) -> Result<Response> {
    let Some(connector) = rootline_signal::connector(&source) else {
        return not_found();
    };
    // An unknown project gets the same answer as a bad signature, so names cannot be probed.
    let Ok(project) = projects::Model::find_by_name(&ctx.db, &project).await else {
        return unauthorized("unknown project");
    };
    let settings = Settings::from_context(&ctx)?;
    let secret = settings.secret(&project.ingest_secret_ref)?;

    let parsed = connector
        .verify(&headers, &body, secret)
        .and_then(|()| connector.parse(&headers, &body));
    let signal = match parsed {
        Ok(Some(signal)) => signal,
        Ok(None) => return format::empty(), // valid, but not an error report
        Err(SignalError::Unauthorized) => return unauthorized("bad signature"),
        Err(SignalError::Invalid(reason)) => return bad_request(reason),
    };

    if let Some(id) = signals::Model::store(&ctx.db, project.id, connector.name(), &signal).await? {
        // Already saved, so a queue problem must not make the sender think it failed.
        if let Err(err) = ProcessSignal::enqueue(&ctx, id).await {
            tracing::warn!(signal_id = id, %err, "could not queue signal, the sweep will");
        }
    }
    format::render().status(StatusCode::ACCEPTED).empty()
}

pub fn routes() -> Routes {
    Routes::new()
        .prefix("/api/ingest")
        .add("/{source}/{project}", post(receive))
}
