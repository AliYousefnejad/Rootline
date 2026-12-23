# Rootline: Rust best practices

Researched 2026-12-23. "Docs" items come from the linked page. "Our rule" items are our own choices.

## Versions
| Item | Version | Source |
|---|---|---|
| Rust | 1.100.1, edition 2024 | [blog](https://blog.rust-lang.org/), [edition guide](https://doc.rust-lang.org/edition-guide/rust-2024/index.html) |
| tokio | 1.55.0 | [docs.rs](https://docs.rs/crate/tokio/latest) |
| axum | 0.8.9 | [docs.rs](https://docs.rs/crate/axum/latest) |
| serde | 1.0.230 | [docs.rs](https://docs.rs/crate/serde/latest) |
| tracing | 0.1.45 | [docs.rs](https://docs.rs/crate/tracing/latest) |
| secrecy | 0.10.3 | [docs.rs](https://docs.rs/secrecy/latest/secrecy/) |

## Workspace
- Docs ([Cargo workspaces](https://doc.rust-lang.org/cargo/reference/workspaces.html)): members share one `Cargo.lock`; use a flat `crates/*` layout; a virtual manifest must set `resolver`; `[workspace.dependencies]` and `[workspace.lints]` are inherited.
- Our rule: `resolver = "3"`, a crate for each part that needs neither database nor web, `unsafe_code = "forbid"`.

## Errors
- Docs ([Rust Book](https://doc.rust-lang.org/book/ch09-03-to-panic-or-not-to-panic.html)): return `Result` by default; `unwrap`/`expect` suit tests and cases known to be valid.
- Our rule: typed errors in libraries, mapped to HTTP status at the edge. Bad input or a Telegram rate limit never panics.

## Lints and format
- Docs ([Clippy](https://doc.rust-lang.org/clippy/)): do not enable the `restriction` group as a whole.
- Our rule: CI runs `cargo fmt --all --check` and `cargo clippy --workspace --all-targets -- -D warnings`.

## Testing
- Docs ([test organization](https://doc.rust-lang.org/book/ch11-03-test-organization.html)): unit tests sit beside the code; integration tests live in `tests/` and use only the public library API.
- Our rule: logic in `lib.rs`, database tests against real PostgreSQL.

## Async and shutdown
- Docs ([shutdown](https://tokio.rs/tokio/topics/shutdown)): detect shutdown, signal tasks (`CancellationToken`), wait for them (`TaskTracker`).
- Docs ([spawn_blocking](https://docs.rs/tokio/latest/tokio/task/fn.spawn_blocking.html)): blocking tasks cannot be aborted; use a dedicated thread for long-running loops; limit CPU-bound work.
- Our rule: no blocking calls. Git runs as a child process with a timeout.

## Database
- Docs ([SELECT](https://www.postgresql.org/docs/current/sql-select.html)): `SKIP LOCKED` suits queue-like tables, not general reads. Loco's queue uses it.
- See [Loco](#loco) for the ORM and migrations.

## Logging and secrets
- Docs ([tracing](https://docs.rs/crate/tracing/latest)): libraries do not set the global subscriber; in async code use `#[instrument]`, not `Span::enter`.
- Docs ([secrecy](https://docs.rs/secrecy/latest/secrecy/)): wrap secrets to avoid accidental debug logging.
- Our rule: skip secrets and request bodies in spans.

## Dependencies
- Docs ([cargo-audit](https://github.com/rustsec/rustsec/tree/main/cargo-audit)): `cargo audit` reports known vulnerabilities.
- Our rule: run it before every release. It is not part of CI yet.

## Loco
Version 1.4.0, edition 2024, minimum Rust 1.94 ([Cargo.toml](https://docs.rs/crate/loco-rs/latest/source/Cargo.toml)).

### Layout and config
- Docs ([database how-to](https://loco.rs/docs/how-to/add-a-database/)): models in `src/models/`; `_entities/` is generated, never edit it; migrations live in a sibling `migration` crate.
- Docs ([workers](https://loco.rs/docs/how-to/add-worker/)): workers in `src/workers/`.
- Docs ([configuration](https://loco.rs/docs/reference/configuration/)): YAML in `config/`; read secrets with `get_env`; set `LOCO_ENV=production`.
- Our rule: follow Loco's folders in the app, and keep self-contained parts in `crates/`.

### Database
- The ORM is SeaORM 2.0. Entities are generated from the database.
- Docs ([deploy](https://loco.rs/docs/how-to/deploy/)): run `cargo loco db migrate` as a release step; no auto-migrate with several instances.
- Our rule: migrations are plain SQL. The upsert on the partial unique index is raw SQL with bound parameters; the rest uses SeaORM.

### Background jobs
- Docs ([queue backends](https://loco.rs/docs/how-to/choose-queue-backend/), [model](https://loco.rs/docs/explanation/background-processing-model/)): the Postgres queue uses table `pg_loco_queue` and `SKIP LOCKED`.
- Reclaiming jobs from a crashed worker is off unless `queue.reaper.age_minutes` is set. Cleanup needs `queue.retention`.
- From the reference shipped with Loco (`rust/.agents/skills/loco/`): `perform_later_unique` collapses equal jobs while one is waiting; `max_retries()` and `retry_backoff()` control retries, and the default is no retry.
- Queueing inside your own transaction is not offered.
- Our rule: jobs are idempotent; enqueue after commit; a scheduled sweep re-enqueues signals left unprocessed.

### Webhooks
- Docs ([verify webhooks](https://loco.rs/docs/how-to/verify-webhooks/)): `SignedWebhook` checks the raw body in constant time, must be the last extractor, and answers 401 on a bad signature.
- Our rule: we verify the raw bytes ourselves in `crates/signal`, because each project has its own secret, while `SignedWebhook` reads one secret per source.
- Docs ([Sentry](https://docs.sentry.io/organization/integrations/integration-platform/webhooks/)): `Sentry-Hook-Signature` is the hex HMAC-SHA256 of the raw body with the Client Secret; answer within 1 second.

### Errors, testing, scheduler
- Docs ([errors](https://loco.rs/docs/how-to/handle-errors/)): return `loco_rs::Result`.
- Docs ([request tests](https://loco.rs/docs/how-to/request-tests/)): use the `testing` feature; `ForegroundBlocking` workers in test config.
- Docs ([scheduler](https://loco.rs/docs/how-to/schedule-jobs/)): schedules are in UTC. Our rule: run one scheduler process.

## Not verified
- The environment field and the order of stack frames are not described in Sentry's documentation. `crates/signal` assumes oldest frame first. Check with a real event.
