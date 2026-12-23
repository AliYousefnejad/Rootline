use loco_rs::prelude::*;
use rootline_git::GitHost;

pub use super::_entities::projects::{self, ActiveModel, Entity, Model};

impl ActiveModelBehavior for ActiveModel {}

impl Model {
    /// # Errors
    /// `EntityNotFound` when there is no such project.
    pub async fn find_by_name(db: &DatabaseConnection, name: &str) -> ModelResult<Self> {
        Entity::find()
            .filter(projects::Column::Name.eq(name))
            .one(db)
            .await?
            .ok_or(ModelError::EntityNotFound)
    }

    /// # Errors
    /// `EntityNotFound` when there is no such project.
    pub async fn find(db: &DatabaseConnection, id: i64) -> ModelResult<Self> {
        Entity::find_by_id(id)
            .one(db)
            .await?
            .ok_or(ModelError::EntityNotFound)
    }

    #[must_use]
    pub fn host(&self) -> GitHost {
        GitHost::parse(&self.git_host).unwrap_or(GitHost::Plain)
    }
}
