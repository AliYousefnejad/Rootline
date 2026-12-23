# Rootline: Technical Architecture (draft 1)

## Shape
A modular monolith: one codebase, one PostgreSQL database, two processes (`api`, `worker`). Language: Rust with the Loco framework first, a Laravel version after stage 1. Loco's own database access and background workers are not yet researched; they may replace the `jobs` table below.

## Flow
```mermaid
flowchart LR
  S[Sentry] -->|webhook| I[ingest]
  CI[CI/CD] -->|deployment| D[deployments]
  I --> Q[(job queue in PostgreSQL)]
  Q --> N[detection] --> C[incidents]
  C --> E[evidence]
  D --> E
  G[GitHub] --> K[code] --> E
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
| `analysis` (stage 4) | Sandboxed AI, draft merge requests only |

A module calls another only through its public interface and does not query its tables.

## Decisions
- **PostgreSQL as the queue:** workers claim jobs with `FOR UPDATE SKIP LOCKED`. One less service to run.
- **Ingest does little:** it answers quickly and leaves the work to the worker.
- **Delivery can repeat:** every signal has a unique external ID, so a resent webhook is counted once. Storing the signal and queueing its job happen in one transaction, as do counting it and marking it processed.
- **Grouping:** fingerprint = hash of exception type and top application frame (file and function). Project and environment are separate key columns.
- **Commit resolution:** `exact`, `inferred`, `ambiguous` or `unknown`.
- **Notifications:** on a new incident, a regression or a spike. Sent through the queue with retries. In the rare case of a crash mid-send, a duplicate message is possible.
- **Suspect lines (stage 1):** the top application frame from the stack trace, plus recent commits that touched it. This is a suspicion, not a proven root cause.

## Security
- Verify every webhook signature.
- Mask secrets and personal data before anything is stored.
- Git access is read-only and limited to the connected repos.
- Secrets come from environment variables.
- The web page requires a login.
- Error text is untrusted input, especially once AI reads it.
