# Rootline

Rootline receives errors from Sentry, groups repeats into one **incident**, and shows the code that was deployed when it happened. It notifies you once, not five thousand times.

It is self-hosted and works with any git server. If you want, an AI looks for a fix, proves it with a test, and hands you a draft to review.

**Status:** early. It works locally and has automated tests, but has not run in production yet.

There are two versions with the same behaviour. Pick the one you prefer to run and change. Automatic fixes are only in the Laravel version so far. Both must pass the cases in [`spec/`](spec/).

| Version | Runs as |
|---|---|
| [`rust/`](rust/) (Loco) | One program |
| [`laravel/`](laravel/) | PHP app with queue workers |

## What it does
- Groups errors by exception type and the application function that failed.
- Finds the commit that was running, and says how sure it is: exact, inferred, ambiguous or unknown.
- Shows the suspect lines and the latest changes to that file.
- Links a returning error to the earlier incident as a **regression**, unless the server was still running code without the fix.
- **Fixes errors automatically** (optional): see [docs/FIXES.md](docs/FIXES.md). It never merges by itself.
- Notifies Telegram, Slack or any URL. Adding a channel is a config change.

## Try it
You need git, curl, openssl, PostgreSQL (or Docker), and either [Rust](https://rustup.rs) or PHP 8.4+ with Composer.

Start PostgreSQL on port 5432, then **one** of the two versions:

```sh
docker compose up -d

cd rust && cargo loco start --all           # Rust, the first build takes a few minutes
cd laravel && composer setup && ./dev       # or Laravel
```

In a second terminal, from the repository root:

```sh
scripts/demo.sh setup                 # sample project and user, prints a password
scripts/demo.sh error 500             # 500 identical errors
```

Open <http://localhost:5150> and sign in as `demo@example.com`. Mark the incident as resolved, run `scripts/demo.sh error` again, and you get a regression.

Without Docker, create the database `rootline_development` and those in [`scripts/create-databases.sql`](scripts/create-databases.sql). Then set `DATABASE_URL` and `TEST_DATABASE_URL` for Rust, or edit `laravel/.env`. The versions use separate databases.

## Use it with your project
See [docs/SETUP.md](docs/SETUP.md) for Sentry, deployments, private repositories and Telegram.

## Documents
| Document | Read it to learn |
|---|---|
| [PRD](docs/PRD.md) | What it is for, and what it will not do |
| [TAD](docs/TAD.md) | How it is built, and why |
| [ERD](docs/ERD.md) | The database |
| [Automatic fixes](docs/FIXES.md) | How the AI works, its limits, and what leaves your machine |
| [Contributing](CONTRIBUTING.md) | How to change it |
| [AGENTS.md](AGENTS.md) | The short version, for coding agents |
| Best practices | [Rust and Loco](docs/BEST_PRACTICES_RUST.md), [Laravel](docs/BEST_PRACTICES_LARAVEL.md) |

## Licence
[MIT](LICENSE). Fork it, change it, use it.
