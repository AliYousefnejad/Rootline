use async_trait::async_trait;
use loco_rs::{
    Result,
    app::{AppContext, Hooks, Initializer},
    bgworker::{BackgroundWorker, Queue},
    boot::{BootResult, StartMode, create_app},
    config::Config,
    controller::AppRoutes,
    environment::Environment,
    prelude::*,
    task::Tasks,
};
use migration::Migrator;
use std::path::Path;

use crate::{controllers, settings::Settings, tasks, workers};

pub struct App;

#[async_trait]
impl Hooks for App {
    fn app_name() -> &'static str {
        env!("CARGO_CRATE_NAME")
    }

    fn app_version() -> String {
        format!(
            "{} ({})",
            env!("CARGO_PKG_VERSION"),
            option_env!("BUILD_SHA").unwrap_or("dev")
        )
    }

    async fn boot(
        mode: StartMode,
        environment: &Environment,
        config: Config,
    ) -> Result<BootResult> {
        create_app::<Self, Migrator>(mode, environment, config).await
    }

    async fn initializers(ctx: &AppContext) -> Result<Vec<Box<dyn Initializer>>> {
        Settings::from_context(ctx)?.validate()?;
        Ok(vec![Box::new(controllers::ViewEngineInitializer)])
    }

    fn routes(_ctx: &AppContext) -> AppRoutes {
        AppRoutes::with_default_routes()
            .add_route(controllers::ingest::routes())
            .add_route(controllers::deployments::routes())
            .add_route(controllers::sessions::routes())
            .add_route(controllers::incidents::routes())
    }

    async fn connect_workers(ctx: &AppContext, queue: &Queue) -> Result<()> {
        queue
            .register(workers::process_signal::ProcessSignal::build(ctx))
            .await?;
        queue
            .register(workers::collect_evidence::CollectEvidence::build(ctx))
            .await?;
        queue
            .register(workers::send_notification::SendNotification::build(ctx))
            .await?;
        Ok(())
    }

    fn register_tasks(tasks: &mut Tasks) {
        tasks.register(tasks::user_create::UserCreate);
        tasks.register(tasks::project_create::ProjectCreate);
        tasks.register(tasks::sweep::Sweep);
        // tasks-inject (do not remove)
    }

    async fn truncate(ctx: &AppContext) -> Result<()> {
        ctx.db
            .execute_unprepared("TRUNCATE users, projects RESTART IDENTITY CASCADE")
            .await?;
        Ok(())
    }

    async fn seed(_ctx: &AppContext, _base: &Path) -> Result<()> {
        Ok(())
    }
}
