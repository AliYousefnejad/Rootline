//! Shared helpers: a real git repository, signed webhooks, and a project to receive them.
use axum_test::TestServer;
use hmac::{Hmac, Mac};
use loco_rs::prelude::*;
use rootline::models::{deployments, projects};
use serde_json::{Value, json};
use sha2::Sha256;
use std::{path::Path, process::Command};

pub const FILE: &str = "app/Services/Payment.php";

pub struct Repo {
    pub dir: tempfile::TempDir,
}

impl Repo {
    pub fn new() -> Self {
        let repo = Self {
            dir: tempfile::tempdir().unwrap(),
        };
        repo.git(&["init", "-q", "-b", "main"]);
        repo
    }

    pub fn path(&self) -> &Path {
        self.dir.path()
    }

    fn git(&self, args: &[&str]) -> String {
        let out = Command::new("git")
            .args([
                "-c",
                "user.name=Test",
                "-c",
                "user.email=test@example.com",
                "-c",
                "commit.gpgsign=false",
            ])
            .args(args)
            .current_dir(self.path())
            .env("GIT_CONFIG_GLOBAL", "/dev/null")
            .output()
            .unwrap();
        assert!(
            out.status.success(),
            "{}",
            String::from_utf8_lossy(&out.stderr)
        );
        String::from_utf8(out.stdout).unwrap().trim().to_string()
    }

    /// Commits a version of the payment file and returns the full SHA.
    pub fn commit(&self, marker: &str) -> String {
        let file = self.path().join(FILE);
        std::fs::create_dir_all(file.parent().unwrap()).unwrap();
        let body: String = (1..=20).map(|n| format!("line {n} {marker}\n")).collect();
        std::fs::write(file, body).unwrap();
        self.git(&["add", "."]);
        self.git(&["commit", "-q", "-m", marker]);
        self.git(&["rev-parse", "HEAD"])
    }
}

/// Each test uses its own project name, because the mirror folder is named after it.
pub async fn project(ctx: &AppContext, name: &str, repo: &Repo) -> projects::Model {
    projects::ActiveModel {
        name: Set(name.into()),
        repo_url: Set(repo.path().display().to_string()),
        git_host: Set("github".into()),
        ingest_secret_ref: Set("test_ingest".into()),
        deploy_token_ref: Set("test_deploy".into()),
        ..Default::default()
    }
    .insert(&ctx.db)
    .await
    .unwrap()
}

pub fn event(id: &str, release: Option<&str>) -> Value {
    json!({
        "action": "triggered",
        "data": { "event": {
            "event_id": id,
            "title": "PaymentException: card declined",
            "environment": "production",
            "release": release,
            "datetime": chrono::Utc::now().to_rfc3339(),
            "web_url": "https://sentry.example.com/issues/1/",
            "exception": { "values": [{
                "type": "PaymentException",
                "value": "card declined",
                "stacktrace": { "frames": [
                    { "filename": "/var/www/html/vendor/framework/Router.php", "function": "run", "lineno": 5, "in_app": false },
                    { "filename": "/var/www/html/app/Services/Payment.php", "function": "charge", "lineno": 10, "in_app": true }
                ]}
            }]}
        }}
    })
}

pub async fn send(request: &TestServer, project: &str, body: &Value) -> u16 {
    let bytes = serde_json::to_vec(body).unwrap();
    let mut mac = Hmac::<Sha256>::new_from_slice(b"test-ingest-secret").unwrap();
    mac.update(&bytes);
    let signature = hex::encode(mac.finalize().into_bytes());
    post(request, project, bytes, &signature).await
}

pub async fn post(request: &TestServer, project: &str, body: Vec<u8>, signature: &str) -> u16 {
    request
        .post(&format!("/api/ingest/sentry/{project}"))
        .add_header("sentry-hook-resource", "event_alert")
        .add_header("sentry-hook-signature", signature)
        .content_type("application/json")
        .bytes(body.into())
        .await
        .status_code()
        .as_u16()
}

/// Adds a deployment at a chosen time, in minutes from now.
pub async fn deployed(
    ctx: &AppContext,
    project: i64,
    sha: &str,
    started: i64,
    finished: Option<i64>,
) {
    let at = |minutes| (chrono::Utc::now() + chrono::Duration::minutes(minutes)).into();
    deployments::ActiveModel {
        project_id: Set(project),
        environment: Set("production".into()),
        commit_sha: Set(sha.into()),
        status: Set(if finished.is_some() {
            "succeeded"
        } else {
            "started"
        }
        .into()),
        started_at: Set(at(started)),
        finished_at: Set(finished.map(at)),
        ..Default::default()
    }
    .insert(&ctx.db)
    .await
    .unwrap();
}
