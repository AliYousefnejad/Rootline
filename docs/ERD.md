# Rootline: Data Model, stage 1 (PostgreSQL, draft 1)

```mermaid
erDiagram
  projects ||--o{ deployments : has
  projects ||--o{ incidents : has
  projects ||--o{ signals : receives
  incidents ||--o{ signals : groups
  incidents |o--o{ incidents : regression_of
  incidents ||--o{ notifications : triggers

  projects {
    bigint id PK
    text name UK
    text repo_url
    text ingest_secret_ref
  }
  deployments {
    bigint id PK
    bigint project_id FK
    text environment
    text commit_sha
    timestamptz started_at
    timestamptz finished_at
    text status
  }
  incidents {
    bigint id PK
    bigint project_id FK
    text environment
    text fingerprint
    text title
    text status
    bigint count
    timestamptz first_seen
    timestamptz last_seen
    timestamptz resolved_at
    text fix_commit_sha
    bigint regression_of FK
  }
  signals {
    bigint id PK
    bigint project_id FK
    bigint incident_id FK
    text source
    text external_id
    text environment
    text release_sha
    text commit_sha
    text commit_confidence
    jsonb payload
    timestamptz occurred_at
    timestamptz processed_at
  }
  notifications {
    bigint id PK
    bigint incident_id FK
    text channel
    text reason
    text status
    int attempts
    timestamptz sent_at
  }
  jobs {
    bigint id PK
    text type
    jsonb payload
    int attempts
    timestamptz run_at
    timestamptz locked_at
  }
```

## Constraints and indexes
```sql
CREATE UNIQUE INDEX incidents_one_open
  ON incidents (project_id, environment, fingerprint) WHERE status = 'open';
CREATE UNIQUE INDEX signals_once ON signals (project_id, source, external_id);
CREATE INDEX signals_by_incident ON signals (incident_id, occurred_at DESC);
CREATE INDEX deployments_by_time ON deployments (project_id, environment, started_at DESC);
CREATE INDEX jobs_ready ON jobs (run_at) WHERE locked_at IS NULL;
```

## Notes
- `signals.incident_id` is empty until the worker processes the signal.
- Every signal is stored at first, so retries stay safe. A retention job trims old payloads later.
- A job whose `locked_at` is too old is released, so a crashed worker loses nothing.
- Channel settings live in configuration, not in the database.
