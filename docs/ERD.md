# Rootline: Data Model (PostgreSQL)

```mermaid
erDiagram
  projects ||--o{ deployments : has
  projects ||--o{ incidents : has
  projects ||--o{ signals : receives
  incidents ||--o{ signals : groups
  incidents |o--o{ incidents : regression_of
  incidents ||--o{ notifications : triggers
  incidents ||--o| fixes : "one try"
  projects ||--o{ fixes : has

  projects {
    bigint id PK
    text name UK
    text repo_url
    text git_host
    text git_username
    text git_credential_ref
    text ingest_secret_ref
    text deploy_token_ref
    text fix_image
    text fix_setup
    text fix_test
    text fix_branch
    text fix_credential_ref
    timestamptz created_at
  }
  fixes {
    bigint id PK
    bigint project_id FK
    bigint incident_id FK
    text status
    text base_sha
    text branch
    bigint request_number
    text request_url
    text merge_sha
    text cause
    text summary
    text diff
    text model
    bigint input_tokens
    bigint output_tokens
    timestamptz created_at
    timestamptz started_at
    timestamptz finished_at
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
    jsonb evidence
  }
  signals {
    bigint id PK
    bigint project_id FK
    bigint incident_id FK
    text source
    text external_id
    text environment
    jsonb payload
    text commit_sha
    text commit_confidence
    jsonb commit_candidates
    timestamptz occurred_at
    timestamptz received_at
    timestamptz processed_at
  }
  notifications {
    bigint id PK
    bigint incident_id FK
    text channel
    text reason
    text status
    int attempts
    text last_error
    timestamptz created_at
    timestamptz sent_at
  }
```

## The indexes that matter
```sql
-- At most one open incident per bug.
CREATE UNIQUE INDEX incidents_one_open
  ON incidents (project_id, environment, fingerprint) WHERE status = 'open';
-- A webhook delivered twice is stored once.
CREATE UNIQUE INDEX signals_once ON signals (project_id, source, external_id);
-- One message per incident, channel and reason (Rust: per incident and channel).
UNIQUE (incident_id, channel, reason)  -- on notifications
```
The full schema is in [`rust/migration/src`](../rust/migration/src).

## Notes
- `fixes` and the `fix_*` columns exist only in the Laravel version. Automatic fixes are on when `fix_test` is set.
- `*_ref` columns hold the **name** of a secret in the config, never the secret.
- `signals.payload` is the masked, reduced signal, not the raw webhook.
- `signals.commit_candidates` holds both commits when the commit is ambiguous.
- `signals.incident_id` is empty until the worker processes the signal.
- Signals are deleted after `signal_retention_days` (90). Incidents keep their count.
- `users` is only for signing in and has no relations. Its columns differ slightly between the versions, so they cannot share a database.
- The job queue tables belong to the framework and are not modelled here.
