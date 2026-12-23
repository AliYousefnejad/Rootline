use chrono::{Duration, Utc};
use loco_rs::prelude::*;
use sea_orm::QuerySelect;

use crate::{
    models::{incidents, notifications, signals},
    settings::Settings,
    workers::{
        collect_evidence::CollectEvidence, process_signal::ProcessSignal,
        send_notification::SendNotification,
    },
};

/// Rows are saved first and queued second. If Rootline stops in between, nothing is queued for
/// them. This task, run every minute by the scheduler, finds and queues such rows again.
pub struct Sweep;

const BATCH: u64 = 1000;

#[async_trait]
impl Task for Sweep {
    fn task(&self) -> TaskInfo {
        TaskInfo {
            name: "sweep".into(),
            detail: "Queue forgotten work again and delete old signals".into(),
        }
    }

    async fn run(&self, ctx: &AppContext, _vars: &task::Vars) -> Result<()> {
        let now = Utc::now();
        // Older than normal processing takes, but not so old that broken rows are retried forever.
        let (from, to) = (now - Duration::days(1), now - Duration::minutes(2));

        let forgotten: Vec<i64> = signals::Entity::find()
            .select_only()
            .column(signals::signals::Column::Id)
            .filter(signals::signals::Column::ProcessedAt.is_null())
            .filter(signals::signals::Column::ReceivedAt.between(from, to))
            .limit(BATCH)
            .into_tuple()
            .all(&ctx.db)
            .await?;
        for id in &forgotten {
            ProcessSignal::enqueue(ctx, *id).await?;
        }

        // A row with attempts is already being retried by the queue.
        let unsent: Vec<i64> = notifications::Entity::find()
            .select_only()
            .column(notifications::notifications::Column::Id)
            .filter(notifications::notifications::Column::Status.eq("pending"))
            .filter(notifications::notifications::Column::Attempts.eq(0))
            .filter(notifications::notifications::Column::CreatedAt.between(from, to))
            .limit(BATCH)
            .into_tuple()
            .all(&ctx.db)
            .await?;
        for id in &unsent {
            SendNotification::enqueue(ctx, *id).await?;
        }

        let bare: Vec<i64> = incidents::Entity::find()
            .select_only()
            .column(incidents::incidents::Column::Id)
            .filter(incidents::incidents::Column::Evidence.is_null())
            .filter(incidents::incidents::Column::LastSeen.between(from, to))
            .limit(BATCH)
            .into_tuple()
            .all(&ctx.db)
            .await?;
        for id in &bare {
            CollectEvidence::enqueue(ctx, *id).await?;
        }

        let keep = Duration::days(i64::from(
            Settings::from_context(ctx)?.signal_retention_days,
        ));
        let deleted = signals::Entity::delete_many()
            .filter(signals::signals::Column::ReceivedAt.lt(now - keep))
            .exec(&ctx.db)
            .await?
            .rows_affected;

        tracing::info!(
            signals = forgotten.len(),
            notifications = unsent.len(),
            incidents = bare.len(),
            deleted,
            "sweep finished"
        );
        Ok(())
    }
}
