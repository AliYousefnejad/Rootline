use loco_rs::prelude::*;
use rootline_signal::Signal;
use sea_orm::sea_query::OnConflict;

pub use super::_entities::signals::{self, ActiveModel, Entity, Model};

impl ActiveModelBehavior for ActiveModel {}

impl Model {
    /// Stores a signal once. Returns its id, or `None` when it was delivered before.
    ///
    /// # Errors
    /// When the database fails.
    pub async fn store(
        db: &DatabaseConnection,
        project_id: i64,
        source: &str,
        signal: &Signal,
    ) -> ModelResult<Option<i64>> {
        let row = ActiveModel {
            project_id: Set(project_id),
            source: Set(source.into()),
            external_id: Set(signal.external_id.clone()),
            environment: Set(signal.environment.clone()),
            payload: Set(serde_json::to_value(signal).map_err(|e| ModelError::Any(e.into()))?),
            occurred_at: Set(signal.occurred_at.into()),
            ..Default::default()
        };
        let inserted = Entity::insert(row)
            .on_conflict(
                OnConflict::columns([
                    signals::Column::ProjectId,
                    signals::Column::Source,
                    signals::Column::ExternalId,
                ])
                .do_nothing()
                .to_owned(),
            )
            .exec(db)
            .await;
        match inserted {
            Ok(result) => Ok(Some(result.last_insert_id)),
            Err(DbErr::RecordNotInserted) => Ok(None),
            Err(e) => Err(e.into()),
        }
    }

    /// # Errors
    /// When the stored payload does not match [`Signal`].
    pub fn signal(&self) -> Result<Signal> {
        Ok(serde_json::from_value(self.payload.clone())?)
    }

    /// # Errors
    /// When the database fails.
    pub async fn latest_for(
        db: &DatabaseConnection,
        incident_id: i64,
    ) -> ModelResult<Option<Self>> {
        Ok(Entity::find()
            .filter(signals::Column::IncidentId.eq(incident_id))
            .order_by_desc(signals::Column::OccurredAt)
            .order_by_desc(signals::Column::Id)
            .one(db)
            .await?)
    }
}
