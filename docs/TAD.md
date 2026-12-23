# Rootline: Technical Architecture (draft 1)

## Shape
A modular monolith: one codebase, one PostgreSQL database, two processes (`api`, `worker`). Language: Rust with the Loco framework first, a Laravel version after stage 1. Loco brings SeaORM and its own PostgreSQL job queue (`pg_loco_queue`).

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
| Module | Responsibility |
|---|---|
| `projects` | Projects, repos, ingest keys |
| `ingest` | Verify signature, mask secrets and personal data, store the raw signal, queue it |
| `detection` | Turn a signal into a common shape and compute its fingerprint |
| `incidents` | Open, count, resolve, link regressions |
| `deployments` | Record deployments and resolve the commit of an event |
| `code` | Keep a mirror clone, read files at a commit, list recent changes |
| `evidence` | Join an incident with its commit, suspect lines and changes |
| `notifications` | Channel interface; Telegram first |
| `analysis` (stage 4) | Sandboxed AI, draft pull/merge requests only |

A module calls another only through its public interface and does not query its tables.

## Decisions
- **PostgreSQL as the queue:** the framework's built-in queue, so there is no extra service and no queue code of our own.
- **Ingest does little:** it answers quickly and leaves the work to the worker.
- **Delivery can repeat:** every signal has a unique external ID, so a resent webhook is counted once. The job is queued after the signal is committed; a scheduled sweep re-queues signals left unprocessed. Counting a signal and marking it processed happen in one transaction.
- **Grouping:** fingerprint = hash of exception type and top application frame (file and function). Project and environment are separate key columns.
- **Commit resolution:** `exact`, `inferred`, `ambiguous` or `unknown`.
- **Notifications:** on a new incident, a regression or a spike. Sent through the queue with retries. In the rare case of a crash mid-send, a duplicate message is possible.
- **Suspect lines (stage 1):** the top application frame from the stack trace, plus recent commits that touched it. This is a suspicion, not a proven root cause.

## Git support
- **Reading code uses plain git** (clone and fetch over HTTPS or SSH), so any git server works, including self-hosted GitLab.
- **Host-specific features** sit behind a `GitHost` interface with `github` and `gitlab` adapters: opening draft pull/merge requests (stage 4) and linking to a file and line.
- Each project stores its repo URL, host type and a reference to its read-only credential.
- Nothing outside the adapters depends on a particular host.

## Security
- Verify every webhook signature.
- Mask secrets and personal data before anything is stored.
- Git access is read-only and limited to the connected repos.
- Secrets come from environment variables.
- The web page requires a login.
- Error text is untrusted input, especially once AI reads it.
