use async_trait::async_trait;
use axum::{Extension, Router};
use loco_rs::{
    app::{AppContext, Initializer},
    controller::views::{ViewEngine, engines},
    prelude::*,
};

pub mod deployments;
pub mod incidents;
pub mod ingest;
pub mod sessions;

/// Loads the HTML templates from `assets/views`.
pub struct ViewEngineInitializer;

#[async_trait]
impl Initializer for ViewEngineInitializer {
    fn name(&self) -> String {
        "view-engine".into()
    }

    async fn after_routes(&self, router: Router, _ctx: &AppContext) -> Result<Router> {
        Ok(router.layer(Extension(ViewEngine::from(engines::TeraView::build()?))))
    }
}
