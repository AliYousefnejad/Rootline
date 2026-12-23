# Rootline

Rootline receives errors from Sentry, groups repeats into one **incident**, and shows the code that was deployed when it happened. It notifies you once, not five thousand times.

It is self-hosted, uses no AI, and works with any git server.

**Status:** stage 1 of 4, early. It works locally and has automated tests, but has not run in production yet.

| Version | State |
|---|---|
| [`rust/`](rust/) (Loco) | Stage 1 works |
| `laravel/` | Planned, same behaviour |

## What it does
- Groups errors by exception type and the application function that failed.
- Finds the commit that was running, and says how sure it is: exact, inferred, ambiguous or unknown.
- Shows the suspect lines and the latest changes to that file.
- Links a returning error to the earlier incident as a **regression**, unless the server was still running code without the fix.
- Notifies Telegram, Slack or any URL. Adding a channel is a config change.

## Try it
You need [Rust](https://rustup.rs), git, curl, openssl, and PostgreSQL (or Docker).

```sh
docker compose up -d                  # PostgreSQL on port 5432
cd rust && cargo loco start --all     # the first build takes a few minutes
```

In a second terminal, from the repository root:

```sh
scripts/demo.sh setup                 # sample project and user, prints a password
scripts/demo.sh error 500             # 500 identical errors
```

Open <http://localhost:5150> and sign in as `demo@example.com`. Mark the incident as resolved, run `scripts/demo.sh error` again, and you get a regression.

Without Docker, create the databases `rootline_development` and `rootline_test` and set `DATABASE_URL` and `TEST_DATABASE_URL`.

## Use it with your project
See [docs/SETUP.md](docs/SETUP.md) for Sentry, deployments, private repositories and Telegram.

## Documents
| Document | Read it to learn |
|---|---|
| [PRD](docs/PRD.md) | What it is for, and what it will not do |
| [TAD](docs/TAD.md) | How it is built, and why |
| [ERD](docs/ERD.md) | The database |
| [Contributing](CONTRIBUTING.md) | How to change it |
| [AGENTS.md](AGENTS.md) | The short version, for coding agents |
| Best practices | [Rust and Loco](docs/BEST_PRACTICES_RUST.md), [Laravel](docs/BEST_PRACTICES_LARAVEL.md) |

## Licence
[MIT](LICENSE). Fork it, change it, use it.
