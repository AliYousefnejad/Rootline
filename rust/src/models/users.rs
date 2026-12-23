use loco_rs::{auth::session::SessionUser, hash, prelude::*};
use uuid::Uuid;

pub use super::_entities::users::{self, ActiveModel, Entity, Model};

impl ActiveModelBehavior for ActiveModel {}

/// Lets handlers take `CurrentUser<users::Model>`.
#[async_trait]
impl SessionUser for Model {
    async fn find_by_session_id(ctx: &AppContext, id: &str) -> Result<Option<Self>> {
        let Ok(pid) = Uuid::parse_str(id) else {
            return Ok(None);
        };
        Ok(Entity::find()
            .filter(users::Column::Pid.eq(pid))
            .one(&ctx.db)
            .await?)
    }
}

impl Model {
    /// # Errors
    /// When the email is taken or the password is too short.
    pub async fn create(db: &DatabaseConnection, email: &str, password: &str) -> ModelResult<Self> {
        if !email.contains('@') {
            return Err(ModelError::msg("that is not an email address"));
        }
        if password.chars().count() < 12 {
            return Err(ModelError::msg("the password needs at least 12 characters"));
        }
        Ok(ActiveModel {
            pid: Set(Uuid::new_v4()),
            email: Set(email.trim().to_lowercase()),
            password: Set(hash::hash_password(password).map_err(|e| ModelError::Any(e.into()))?),
            ..Default::default()
        }
        .insert(db)
        .await?)
    }

    /// # Errors
    /// When the database fails. Wrong credentials are `Ok(None)`.
    pub async fn authenticate(
        db: &DatabaseConnection,
        email: &str,
        password: &str,
    ) -> ModelResult<Option<Self>> {
        let user = Entity::find()
            .filter(users::Column::Email.eq(email.trim().to_lowercase()))
            .one(db)
            .await?;
        let Some(user) = user else {
            // Same amount of work as a real check, so timing does not reveal which emails exist.
            let _ = hash::hash_password(password);
            return Ok(None);
        };
        Ok(hash::verify_password(password, &user.password).then_some(user))
    }
}
