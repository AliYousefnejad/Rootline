use loco_rs::prelude::*;

pub use super::_entities::notifications::{self, ActiveModel, Entity, Model};

impl ActiveModelBehavior for ActiveModel {}

impl Model {
    /// # Errors
    /// When the database fails.
    pub async fn for_incident(db: &DatabaseConnection, incident_id: i64) -> ModelResult<Vec<Self>> {
        Ok(Entity::find()
            .filter(notifications::Column::IncidentId.eq(incident_id))
            .order_by_asc(notifications::Column::Id)
            .all(db)
            .await?)
    }
}

impl ActiveModel {
    /// # Errors
    /// When the database fails.
    pub async fn sent(mut self, db: &DatabaseConnection) -> ModelResult<Model> {
        self.status = Set("sent".into());
        self.sent_at = Set(Some(chrono::Utc::now().into()));
        self.last_error = Set(None);
        Ok(self.update(db).await?)
    }

    /// Records a failed attempt. `give_up` stops further tries.
    ///
    /// # Errors
    /// When the database fails.
    pub async fn attempt_failed(
        mut self,
        db: &DatabaseConnection,
        error: &str,
        give_up: bool,
    ) -> ModelResult<Model> {
        let attempts = self.attempts.take().unwrap_or(0) + 1;
        self.attempts = Set(attempts);
        self.last_error = Set(Some(error.into()));
        if give_up {
            self.status = Set("failed".into());
        }
        Ok(self.update(db).await?)
    }
}
