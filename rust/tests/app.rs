//! End-to-end tests: a webhook comes in over HTTP, we look at what a user would see.
//! They need PostgreSQL, see the README.
mod support;

use axum_test::TestServer;
use loco_rs::{
    prelude::*,
    testing::prelude::{request, sign_in},
};
use rootline::{
    app::App,
    models::{
        deployments::CommitGuess,
        incidents::{self, Outcome},
        notifications, signals, users,
    },
    workers::send_notification::{SendNotification, SendNotificationArgs},
};
use serde_json::json;
use serial_test::serial;
use support::{FILE, Repo, deployed, event, post, project, send};

async fn all_incidents(ctx: &AppContext) -> Vec<incidents::Model> {
    incidents::Entity::find()
        .order_by_asc(incidents::incidents::Column::Id)
        .all(&ctx.db)
        .await
        .unwrap()
}

async fn all_signals(ctx: &AppContext) -> Vec<signals::Model> {
    signals::Entity::find()
        .order_by_asc(signals::signals::Column::Id)
        .all(&ctx.db)
        .await
        .unwrap()
}

async fn log_in(request: &mut TestServer, ctx: &AppContext) {
    let user = users::Model::create(&ctx.db, "dev@example.com", "a long password")
        .await
        .unwrap();
    sign_in(request, ctx, user.pid.to_string()).await.unwrap();
}

#[tokio::test]
#[serial]
async fn rejects_unsigned_and_unknown() {
    request::<App, _, _>(|request, ctx| async move {
        project(&ctx, "reject", &Repo::new()).await;
        let body = serde_json::to_vec(&event("e1", None)).unwrap();
        assert_eq!(post(&request, "reject", body.clone(), "").await, 401);
        assert_eq!(post(&request, "reject", body, &"0".repeat(64)).await, 401);
        assert_eq!(
            send(&request, "no-such-project", &event("e1", None)).await,
            401
        );
        assert!(all_signals(&ctx).await.is_empty());
    })
    .await;
}

#[tokio::test]
#[serial]
async fn repeats_are_counted_and_redeliveries_are_not() {
    request::<App, _, _>(|request, ctx| async move {
        project(&ctx, "count", &Repo::new()).await;
        for n in 0..20 {
            assert_eq!(
                send(&request, "count", &event(&format!("e{n}"), None)).await,
                202
            );
        }
        // Sentry delivers the first one again.
        assert_eq!(send(&request, "count", &event("e0", None)).await, 202);

        let incidents = all_incidents(&ctx).await;
        assert_eq!(incidents.len(), 1);
        assert_eq!(incidents[0].count, 20);
    })
    .await;
}

#[tokio::test]
#[serial]
async fn parallel_workers_open_only_one_incident() {
    request::<App, _, _>(|_request, ctx| async move {
        let project = project(&ctx, "parallel", &Repo::new()).await;
        let mut handles = vec![];
        for n in 0..40 {
            let db = ctx.db.clone();
            handles.push(tokio::spawn(async move {
                let body = serde_json::to_vec(&event(&format!("p{n}"), None)).unwrap();
                let mut headers = axum::http::HeaderMap::new();
                headers.insert("sentry-hook-resource", "event_alert".parse().unwrap());
                let connector = rootline_signal::connector("sentry").unwrap();
                let signal = connector.parse(&headers, &body).unwrap().unwrap();
                let id = signals::Model::store(&db, project.id, "sentry", &signal)
                    .await
                    .unwrap()
                    .unwrap();
                let row = signals::Entity::find_by_id(id)
                    .one(&db)
                    .await
                    .unwrap()
                    .unwrap();
                // Two workers get the same job.
                let record = || {
                    incidents::Model::record(&db, &row, &signal, &CommitGuess::Unknown, None, &[])
                };
                let (a, b) = tokio::join!(record(), record());
                [a.unwrap(), b.unwrap()]
            }));
        }
        let mut opened = 0;
        for handle in handles {
            for outcome in handle.await.unwrap() {
                opened += usize::from(matches!(outcome, Outcome::Opened { .. }));
            }
        }
        let incidents = all_incidents(&ctx).await;
        assert_eq!((incidents.len(), opened, incidents[0].count), (1, 1, 40));
    })
    .await;
}

#[tokio::test]
#[serial]
async fn shows_the_code_of_the_released_commit() {
    request::<App, _, _>(|request, ctx| async move {
        let repo = Repo::new();
        let old = repo.commit("old");
        repo.commit("new");
        project(&ctx, "evidence", &repo).await;
        send(&request, "evidence", &event("e1", Some(&old))).await;

        assert_eq!(
            all_signals(&ctx).await[0].commit_confidence.as_deref(),
            Some("exact")
        );
        let evidence = all_incidents(&ctx).await[0].evidence().unwrap().unwrap();
        assert_eq!(evidence.note, None);
        let place = &evidence.places[0];
        assert_eq!(
            (place.commit.as_str(), place.path.as_deref(), place.line),
            (old.as_str(), Some(FILE), Some(10))
        );
        let hit = place.code.iter().find(|l| l.number == 10).unwrap();
        assert_eq!(hit.text, "line 10 old");
        assert_eq!(
            place.recent_commits.len(),
            1,
            "newer commits were not deployed"
        );
    })
    .await;
}

#[tokio::test]
#[serial]
async fn an_error_during_a_deployment_is_ambiguous() {
    request::<App, _, _>(|request, ctx| async move {
        let repo = Repo::new();
        let (old, new) = (repo.commit("old"), repo.commit("new"));
        let project = project(&ctx, "window", &repo).await;
        deployed(&ctx, project.id, &old, -60, Some(-59)).await;
        deployed(&ctx, project.id, &new, -1, None).await;
        send(&request, "window", &event("e1", None)).await;

        let signal = &all_signals(&ctx).await[0];
        assert_eq!(signal.commit_confidence.as_deref(), Some("ambiguous"));
        assert_eq!(signal.commit_sha, None);
        let evidence = all_incidents(&ctx).await[0].evidence().unwrap().unwrap();
        let commits: Vec<_> = evidence.places.iter().map(|p| p.commit.clone()).collect();
        assert_eq!(commits, [old, new]);
    })
    .await;
}

#[tokio::test]
#[serial]
async fn a_return_after_resolving_is_a_linked_regression() {
    request::<App, _, _>(|mut request, ctx| async move {
        project(&ctx, "regress", &Repo::new()).await;
        send(&request, "regress", &event("e1", None)).await;
        log_in(&mut request, &ctx).await;
        let first = all_incidents(&ctx).await[0].id;
        request
            .post(&format!("/incidents/{first}/resolve"))
            .form(&json!({}))
            .await;
        send(&request, "regress", &event("e2", None)).await;

        let incidents = all_incidents(&ctx).await;
        assert_eq!(incidents.len(), 2);
        assert_eq!(incidents[0].status, "resolved");
        assert_eq!(
            (incidents[1].status.as_str(), incidents[1].regression_of),
            ("open", Some(first))
        );
    })
    .await;
}

#[tokio::test]
#[serial]
async fn old_code_still_running_is_not_a_regression() {
    request::<App, _, _>(|mut request, ctx| async move {
        let repo = Repo::new();
        let old = repo.commit("old");
        project(&ctx, "stale", &repo).await;
        send(&request, "stale", &event("e1", Some(&old))).await;
        // The fix is newer than the mirror, so resolving has to fetch it.
        let fix = repo.commit("fix");
        log_in(&mut request, &ctx).await;
        let id = all_incidents(&ctx).await[0].id;
        let resolve = format!("/incidents/{id}/resolve");

        let wrong = request
            .post(&resolve)
            .form(&json!({ "fix_commit": "f".repeat(40) }))
            .await;
        assert_eq!(wrong.status_code(), 400);
        request
            .post(&resolve)
            .form(&json!({ "fix_commit": &fix[..10] }))
            .await;
        assert_eq!(
            all_incidents(&ctx).await[0].fix_commit_sha.as_deref(),
            Some(fix.as_str())
        );

        // A server that still runs the old commit.
        send(&request, "stale", &event("e2", Some(&old))).await;
        let incidents = all_incidents(&ctx).await;
        assert_eq!((incidents.len(), incidents[0].count), (1, 2));

        // The fixed commit fails too: the fix did not work.
        send(&request, "stale", &event("e3", Some(&fix))).await;
        assert_eq!(all_incidents(&ctx).await[1].regression_of, Some(id));
    })
    .await;
}

#[tokio::test]
#[serial]
async fn deployments_need_the_token() {
    request::<App, _, _>(|request, ctx| async move {
        project(&ctx, "deploy", &Repo::new()).await;
        let url = "/api/projects/deploy/deployments";
        let report = |status: &str| json!({ "environment": "production", "commit_sha": "a".repeat(40), "status": status });
        assert_eq!(request.post(url).json(&report("started")).await.status_code(), 401);
        let with_token = |body: serde_json::Value| {
            request.post(url).add_header("authorization", "Bearer test-deploy-token").json(&body)
        };
        let started = with_token(report("started")).await;
        assert_eq!(started.status_code(), 201);
        let finished = with_token(report("succeeded")).await;
        assert_eq!(finished.json::<serde_json::Value>()["id"], started.json::<serde_json::Value>()["id"]);
        let short = json!({ "environment": "production", "commit_sha": "abc", "status": "started" });
        assert_eq!(with_token(short).await.status_code(), 400);
    })
    .await;
}

#[tokio::test]
#[serial]
async fn pages_need_a_login_and_escape_error_text() {
    request::<App, _, _>(|mut request, ctx| async move {
        project(&ctx, "pages", &Repo::new()).await;
        let mut hostile = event("e1", None);
        hostile["data"]["event"]["title"] = json!("<script>alert(1)</script>");
        send(&request, "pages", &hostile).await;
        let id = all_incidents(&ctx).await[0].id;
        let page = format!("/incidents/{id}");

        assert!(!request.get("/").await.text().contains("alert(1)"));
        assert!(!request.get(&page).await.text().contains("alert(1)"));
        let refused = request
            .post(&format!("{page}/resolve"))
            .form(&json!({}))
            .await;
        assert_ne!(refused.status_code(), 200);
        assert_eq!(all_incidents(&ctx).await[0].status, "open");

        log_in(&mut request, &ctx).await;
        for url in ["/", page.as_str()] {
            let html = request.get(url).await;
            html.assert_status_ok();
            assert!(
                html.text().contains("&lt;script&gt;alert(1)"),
                "{url}: {}",
                html.text()
            );
            assert!(!html.text().contains("<script>"));
        }
    })
    .await;
}

#[tokio::test]
#[serial]
async fn signing_in_needs_the_right_password() {
    request::<App, _, _>(|request, ctx| async move {
        users::Model::create(&ctx.db, "dev@example.com", "a long password")
            .await
            .unwrap();
        let try_with = |password: &str| {
            request
                .post("/sign-in")
                .form(&json!({ "email": "Dev@example.com", "password": password }))
        };
        assert_eq!(try_with("wrong").await.status_code(), 401);
        let ok = try_with("a long password").await;
        assert_eq!(ok.status_code(), 303);
        assert!(ok.headers().contains_key("set-cookie"));
    })
    .await;
}

#[tokio::test]
#[serial]
async fn a_new_incident_reaches_every_configured_channel() {
    request::<App, _, _>(|request, ctx| async move {
        let project = project(&ctx, "notify", &Repo::new()).await;
        send(&request, "notify", &event("e1", None)).await;
        let incident = all_incidents(&ctx).await[0].id;

        // A tiny receiver that keeps what it gets.
        let (tx, mut rx) = tokio::sync::mpsc::unbounded_channel::<serde_json::Value>();
        let receiver = axum::Router::new().route(
            "/hook",
            axum::routing::post(
                move |axum::Json(body): axum::Json<serde_json::Value>| async move {
                    tx.send(body).unwrap();
                },
            ),
        );
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let url = format!("http://{}/hook", listener.local_addr().unwrap());
        tokio::spawn(async move { axum::serve(listener, receiver).await });

        let mut ctx = ctx.clone();
        ctx.config.settings.as_mut().unwrap()["notifications"] =
            json!([{ "type": "webhook", "name": "hook", "url": url }]);
        let add = |channel: &str| {
            notifications::ActiveModel {
                incident_id: Set(incident),
                channel: Set(channel.into()),
                reason: Set("new".into()),
                ..Default::default()
            }
            .insert(&ctx.db)
        };
        let (good, removed) = (add("hook").await.unwrap(), add("removed").await.unwrap());
        let worker = SendNotification::build(&ctx);
        for id in [good.id, good.id, removed.id] {
            worker
                .perform(SendNotificationArgs {
                    notification_id: id,
                })
                .await
                .unwrap();
        }

        let message = rx.recv().await.unwrap();
        assert_eq!(message["project"], project.name);
        assert!(
            message["url"]
                .as_str()
                .unwrap()
                .ends_with(&format!("/incidents/{incident}"))
        );
        assert!(rx.try_recv().is_err(), "sent once only");
        let rows = notifications::Model::for_incident(&ctx.db, incident)
            .await
            .unwrap();
        assert_eq!(
            [rows[0].status.as_str(), rows[1].status.as_str()],
            ["sent", "failed"]
        );
    })
    .await;
}
