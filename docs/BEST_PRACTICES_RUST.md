# Rootline: Rust best practices

Researched 2026-12-23. "Docs" items come from the linked page. "Our rule" items are our own choices.

## Versions
| Item | Version | Source |
|---|---|---|
| Rust | 1.100.1, edition 2024 | [blog](https://blog.rust-lang.org/), [edition guide](https://doc.rust-lang.org/edition-guide/rust-2024/index.html) |
| tokio | 1.55.0 | [docs.rs](https://docs.rs/crate/tokio/latest) |
| axum | 0.8.9 | [docs.rs](https://docs.rs/crate/axum/latest) |
| sqlx | 0.9.1 | [docs.rs](https://docs.rs/crate/sqlx/latest) |
| serde | 1.0.230 | [docs.rs](https://docs.rs/crate/serde/latest) |
| tracing | 0.1.45 | [docs.rs](https://docs.rs/crate/tracing/latest) |
| secrecy | 0.10.3 | [docs.rs](https://docs.rs/secrecy/latest/secrecy/) |

## Workspace
- Docs ([Cargo workspaces](https://doc.rust-lang.org/cargo/reference/workspaces.html)): members share one `Cargo.lock`; use a flat `crates/*` layout; a virtual manifest must set `resolver`; `[workspace.dependencies]` and `[workspace.lints]` are inherited.
- Our rule: `resolver = "3"`, one crate per module, thin binaries, `unsafe_code = "forbid"`.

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
- Our rule: the worker loop is async; git calls use `spawn_blocking` with a semaphore.

## Database
- Docs ([query!](https://docs.rs/sqlx/latest/sqlx/macro.query.html)): commit `.sqlx` from `cargo sqlx prepare` and check it in CI; nullability of bind parameters is not checked at compile time.
- Docs ([migrations](https://docs.rs/sqlx/latest/sqlx/migrate/index.html)): files are `<VERSION>_<DESCRIPTION>.sql`.
- Docs ([SELECT](https://www.postgresql.org/docs/current/sql-select.html)): `SKIP LOCKED` suits queue-like tables, not general reads.
- Our rule: claim jobs in a short transaction with a lease, so a crashed worker's job is reclaimed.

## Logging and secrets
- Docs ([tracing](https://docs.rs/crate/tracing/latest)): libraries do not set the global subscriber; in async code use `#[instrument]`, not `Span::enter`.
- Docs ([secrecy](https://docs.rs/secrecy/latest/secrecy/)): wrap secrets to avoid accidental debug logging.
- Our rule: skip secrets and request bodies in spans.

## Dependencies
- Docs ([cargo-audit](https://github.com/rustsec/rustsec/tree/main/cargo-audit)): `cargo audit` reports known vulnerabilities.
- Our rule: run it in CI.

## Loco
Version 1.4.0, edition 2024, minimum Rust 1.94 ([Cargo.toml](https://docs.rs/crate/loco-rs/latest/source/Cargo.toml)).

### Layout and config
- Docs ([database how-to](https://loco.rs/docs/how-to/add-a-database/)): models in `src/models/`; `_entities/` is generated, never edit it; migrations live in a sibling `migration` crate.
- Docs ([workers](https://loco.rs/docs/how-to/add-worker/)): workers in `src/workers/`.
- Docs ([configuration](https://loco.rs/docs/reference/configuration/)): YAML in `config/`; read secrets with `get_env`; set `LOCO_ENV=production`.
- Our rule: one Loco app with a folder per module. Split into crates only if needed (the docs describe no modular pattern).

### Database
- The ORM is SeaORM 2.0, so use it instead of direct `sqlx` queries. The `.sqlx` rule above does not apply.
- Docs ([deploy](https://loco.rs/docs/how-to/deploy/)): run `cargo loco db migrate` as a release step; no auto-migrate with several instances.
- Our rule: partial unique indexes and upserts may need raw SQL. Not yet verified.

### Background jobs
- Docs ([queue backends](https://loco.rs/docs/how-to/choose-queue-backend/), [model](https://loco.rs/docs/explanation/background-processing-model/)): the Postgres queue uses table `pg_loco_queue` and `SKIP LOCKED`.
- Reclaiming jobs from a crashed worker is off unless `queue.reaper.age_minutes` is set. Cleanup needs `queue.retention`.
- Not documented in the pages read: automatic retry and backoff, unique jobs, enqueueing inside your own transaction.
- Our rule: jobs are idempotent; enqueue after commit; a scheduled sweep re-enqueues signals left unprocessed.

### Webhooks
- Docs ([verify webhooks](https://loco.rs/docs/how-to/verify-webhooks/)): `SignedWebhook` checks the raw body in constant time, must be the last extractor, and answers 401 on a bad signature.
- Our rule: check that Sentry's header and format fit it; otherwise verify the raw bytes ourselves.

### Errors, testing, scheduler
- Docs ([errors](https://loco.rs/docs/how-to/handle-errors/)): return `loco_rs::Result`.
- Docs ([request tests](https://loco.rs/docs/how-to/request-tests/)): use the `testing` feature; `ForegroundBlocking` workers in test config.
- Docs ([scheduler](https://loco.rs/docs/how-to/schedule-jobs/)): schedules are in UTC. Our rule: run one scheduler process.

## Not yet researched
Verify before writing the related code: Sentry's webhook signature, the HTTP client for Telegram, the git library, SeaORM raw SQL and transactions.
