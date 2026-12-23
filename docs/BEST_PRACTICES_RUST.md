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

## Not yet researched
The chosen framework is Loco. Its docs have not been read; the database and worker rules above may change once they are.
Verify these before writing the related code: webhook signature verification (Sentry), the HTTP client for Telegram, the git library, axum graceful shutdown, sqlx transactions.
