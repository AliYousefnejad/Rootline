use loco_rs::prelude::*;
use rootline_git::GitHost;

use crate::{models::projects, settings::Settings};

pub struct ProjectCreate;

#[async_trait]
impl Task for ProjectCreate {
    fn task(&self) -> TaskInfo {
        TaskInfo {
            name: "project_create".into(),
            detail:
                "Add a project and check that its repository can be read. Usage: project_create \
                     name:shop repo:https://github.com/you/shop.git host:github|gitlab|plain \
                     ingest_secret:NAME deploy_token:NAME [git_credential:NAME] [git_username:USER]"
                    .into(),
        }
    }

    async fn run(&self, ctx: &AppContext, vars: &task::Vars) -> Result<()> {
        let optional = |key: &str| vars.cli_arg(key).ok().map(ToString::to_string);
        let host = vars.cli_arg("host")?;
        if GitHost::parse(host).is_none() {
            return Err(Error::string("host must be github, gitlab or plain"));
        }
        let settings = Settings::from_context(ctx)?;
        let project = projects::Model {
            id: 0,
            name: vars.cli_arg("name")?.into(),
            repo_url: vars.cli_arg("repo")?.into(),
            git_host: host.into(),
            git_username: optional("git_username"),
            git_credential_ref: optional("git_credential"),
            ingest_secret_ref: vars.cli_arg("ingest_secret")?.into(),
            deploy_token_ref: vars.cli_arg("deploy_token")?.into(),
            created_at: chrono::Utc::now().into(),
        };
        // Find mistakes now, not when the first error arrives.
        settings.secret(&project.ingest_secret_ref)?;
        settings.secret(&project.deploy_token_ref)?;
        let credential = settings.git_credential(&project)?;
        println!("Reading {} ...", project.repo_url);
        settings
            .mirrors()
            .sync(&project.name, &project.repo_url, credential.as_ref())
            .await
            .map_err(|e| Error::string(&e.to_string()))?;

        let mut row = project.clone().into_active_model().reset_all();
        row.id = sea_orm::ActiveValue::NotSet;
        row.insert(&ctx.db).await?;
        println!(
            "Created project {name}\nSentry webhook: {base}/api/ingest/sentry/{name}\nDeployments:    {base}/api/projects/{name}/deployments",
            name = project.name,
            base = settings.base_url.trim_end_matches('/'),
        );
        Ok(())
    }
}
