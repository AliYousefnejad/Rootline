# Guide for coding agents

Rootline groups production errors into incidents and shows the deployed code behind them. Read [docs/TAD.md](docs/TAD.md) before changing behaviour.

There are two versions with the same behaviour, `rust/` and `laravel/`. The rules below apply to both. For the Laravel paths and checks see [laravel/AGENTS.md](laravel/AGENTS.md).

## Where things are in the Rust version
| Path | Content |
|---|---|
| `rust/src/controllers/` | HTTP: `ingest` (webhooks), `deployments` (CI/CD), `incidents` and `sessions` (pages) |
| `rust/src/workers/` | Jobs: `process_signal`, then `collect_evidence` and `send_notification` |
| `rust/src/models/` | Domain logic. `incidents.rs` counts and groups, `deployments.rs` finds the commit |
| `rust/src/models/_entities/` | Generated from the database, never edit |
| `rust/src/tasks/` | Commands, and `sweep`, which runs every minute |
| `rust/crates/signal` | Reads error reports. Add a tool here |
| `rust/crates/git` | Reads repositories. Add a git host here |
| `rust/crates/notify` | Sends messages. Add a channel here |
| `rust/migration/` | Database schema |
| `rust/tests/app.rs` | End-to-end tests, the best description of the behaviour |
| `rust/.agents/skills/loco/` | Reference for the Loco framework |

## Check your work
From `rust/`, with PostgreSQL running (`docker compose up -d`):

```sh
cargo fmt --all
cargo clippy --workspace --all-targets -- -D warnings
cargo test --workspace
```

## Rules that must stay true
1. One open incident per project, environment and fingerprint. The partial unique index `incidents_one_open` enforces it.
2. Counting a signal and marking it processed happen in one transaction. Jobs may run twice.
3. Never guess a commit silently. Record `exact`, `inferred`, `ambiguous` or `unknown`.
4. Save first, queue second. `sweep` repairs what was never queued.
5. No network or git calls inside a database transaction.
6. Mask error text before storing it. Treat it as hostile when showing it.
7. Secrets never appear in logs, errors, command arguments or the database.
8. Rootline never merges or deploys. It pushes only new branches below `rootline/`, and only with a proven fix.
9. The AI gets no shell, no network and no path to the disk. A new ability for it needs a test that shows how it could be abused.

## Conventions
- A change of behaviour goes into both versions, and into [`spec/`](spec/) where it fits.
- Settings come from `ctx.config`, never from `std::env`.
- Do not change a migration that was released. Add a new one, then run `cargo loco db entities`.
- Changing `fingerprint()` splits existing incidents. Mention it in the commit.
- Update the matching document in `docs/` together with the code.
