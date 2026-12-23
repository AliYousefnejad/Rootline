# Rootline: Technical Architecture

## Shape
A modular monolith: one codebase and one PostgreSQL database. The server, worker and scheduler can run as one process or separately. The Rust version uses the Loco framework, which brings SeaORM and a job queue in PostgreSQL. The Laravel version has the same tables, addresses, rules and pages, and uses Laravel's database queue. The cases in [`spec/`](../spec) keep both versions equal, down to the fingerprint.

## Flow
```mermaid
flowchart LR
  S[Sentry] -->|webhook| I[ingest]
  CI[CI/CD] -->|deployment| D[deployments]
  I --> Q[(job queue in PostgreSQL)]
  Q --> N[detection] --> C[incidents]
  C --> E[evidence]
  D --> E
  G[Git repo: GitHub, GitLab, any] --> K[code] --> E
  C --> T[notifications] --> TG[Telegram]
  E --> W[web page]
```

## Modules
| Module | Where (`rust/`) | Responsibility |
|---|---|---|
| signal | `crates/signal` | Verify a webhook, turn it into a common `Signal`, mask it, compute its fingerprint |
| git | `crates/git` | Mirror repositories, read files at a commit, build links |
| notify | `crates/notify` | Send messages to channels |
| ingest | `src/controllers/ingest.rs` | Receive, store, queue |
| incidents | `src/models/incidents.rs`, `src/workers/process_signal.rs` | Open, count, resolve, link regressions |
| deployments | `src/models/deployments.rs` | Record deployments, find the commit of an event |
| evidence | `src/workers/collect_evidence.rs` | Join an incident with commit, suspect lines and changes |
| fix (Laravel only) | `laravel/app/Modules/Ai`, `laravel/app/Modules/Fix`, `laravel/app/Jobs/FixIncident.php` | Let an AI look for a fix, prove it, open a draft |

The three crates know nothing about the database or the web. They can be tested, reused and replaced alone.

In the Laravel version the first three are `app/Modules/Signal`, `Git` and `Notify`. Its [guide](../laravel/AGENTS.md) maps the rest.

## Decisions
- **PostgreSQL as the queue:** the framework's built-in queue, so there is no extra service and no queue code of our own.
- **Ingest does little:** it answers quickly and leaves the work to the worker.
- **Delivery can repeat:** every signal has a unique external ID, so a resent webhook is counted once. The job is queued after the signal is committed; a scheduled sweep re-queues signals left unprocessed. Counting a signal and marking it processed happen in one transaction.
- **Grouping:** fingerprint = hash of exception type and top application frame (file and function). Project and environment are separate key columns.
- **Commit resolution:** `exact`, `inferred`, `ambiguous` or `unknown`.
- **Commit during a deployment:** a deployment that never reported its end counts as running until a later one succeeds.
- **Regression or old code:** when an incident was resolved with a fix commit, `git merge-base --is-ancestor` tells whether the failing commit contains it. If not, the error is counted on the resolved incident. When git cannot tell, Rootline reports a regression: a false alarm is better than silence.
- **Late errors:** an error that happened before the incident was resolved is counted there too.
- **Notifications:** on a new incident or a regression, one job per channel, so a broken channel does not hold back the others. Sent through the queue with retries. In the rare case of a crash mid-send, a duplicate message is possible.
- **Suspect lines (stage 1):** the top application frame from the stack trace, plus recent commits that touched it. This is a suspicion, not a proven root cause.

## Automatic fixes
See [FIXES.md](FIXES.md) for the behaviour. The decisions behind it:
- **The AI has no shell and no files.** It gets eight small tools. Reading goes through git objects and changes stay in memory, so links in a repository lead nowhere.
- **Proof instead of trust.** `Proof` runs the tests three times. The third run, with the old tests, exists because the easiest way to make tests pass is to weaken them.
- **One neutral conversation format** with an adapter per provider API. The provider's own message is stored and sent back unchanged.
- **A queue and worker of its own**, so a fix that takes minutes never delays new errors.
- **No second try after a crash**, because each one costs money. The page shows what happened.
- **The base is the newest target branch**, not the deployed commit, because that is what the change is merged into. A bug that is already fixed there cannot be reproduced, so nothing is published.

## Git support
- **Reading code uses plain git** (clone and fetch over HTTPS or SSH), so any git server works, including self-hosted GitLab.
- **Host-specific features** sit behind a `GitHost` interface with `github` and `gitlab` adapters: opening draft pull/merge requests (stage 4) and linking to a file and line.
- Each project stores its repo URL, host type and a reference to its read-only credential.
- Nothing outside the adapters depends on a particular host.

## Security
- Verify every webhook signature.
- Mask secrets and personal data in error text. Only the reduced `Signal` is stored, never the raw webhook. Masking works by patterns and can miss unusual formats.
- Reading uses a read-only credential. Automatic fixes use a second one, and only push new branches below `rootline/`.
- Secrets come from environment variables.
- The web page requires a login. Users are created on the command line.
- Repository addresses are limited to HTTPS and SSH, and git runs without hooks or user config.
- Error text is untrusted input, especially once AI reads it.
