use loco_rs::{hash, prelude::*};

use crate::models::users;

pub struct UserCreate;

#[async_trait]
impl Task for UserCreate {
    fn task(&self) -> TaskInfo {
        TaskInfo {
            name: "user_create".into(),
            detail: "Create a user and print a random password. Usage: user_create email:you@example.com".into(),
        }
    }

    async fn run(&self, ctx: &AppContext, vars: &task::Vars) -> Result<()> {
        let email = vars.cli_arg("email")?;
        // Generated instead of passed in, so it does not end up in the shell history.
        let password = hash::random_string(24);
        let user = users::Model::create(&ctx.db, email, &password).await?;
        println!("Created {}\nPassword: {password}", user.email);
        Ok(())
    }
}
