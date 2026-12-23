<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Plain SQL, because the partial unique index is the heart of the design and the schema builder
// has no method for it. Same tables as the Rust version, see docs/ERD.md.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE projects (
                id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                name                TEXT NOT NULL UNIQUE,
                repo_url            TEXT NOT NULL,
                git_host            TEXT NOT NULL,
                git_username        TEXT,
                git_credential_ref  TEXT,
                ingest_secret_ref   TEXT NOT NULL,
                deploy_token_ref    TEXT NOT NULL,
                created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
            );

            CREATE TABLE deployments (
                id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                project_id   BIGINT NOT NULL REFERENCES projects (id) ON DELETE CASCADE,
                environment  TEXT NOT NULL,
                commit_sha   TEXT NOT NULL,
                status       TEXT NOT NULL CHECK (status IN ('started', 'succeeded', 'failed')),
                started_at   TIMESTAMPTZ NOT NULL,
                finished_at  TIMESTAMPTZ,
                CHECK ((status = 'started') = (finished_at IS NULL))
            );
            CREATE INDEX deployments_by_time ON deployments (project_id, environment, started_at DESC);

            CREATE TABLE incidents (
                id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                project_id      BIGINT NOT NULL REFERENCES projects (id) ON DELETE CASCADE,
                environment     TEXT NOT NULL,
                fingerprint     TEXT NOT NULL,
                title           TEXT NOT NULL,
                status          TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'resolved')),
                count           BIGINT NOT NULL DEFAULT 1,
                first_seen      TIMESTAMPTZ NOT NULL,
                last_seen       TIMESTAMPTZ NOT NULL,
                resolved_at     TIMESTAMPTZ,
                fix_commit_sha  TEXT,
                regression_of   BIGINT REFERENCES incidents (id) ON DELETE SET NULL,
                evidence        JSONB,
                CHECK ((status = 'resolved') = (resolved_at IS NOT NULL))
            );
            -- At most one open incident per bug. This is what turns 5,000 errors into one row.
            CREATE UNIQUE INDEX incidents_one_open
                ON incidents (project_id, environment, fingerprint) WHERE status = 'open';
            CREATE INDEX incidents_by_key ON incidents (project_id, environment, fingerprint, id DESC);
            CREATE INDEX incidents_by_last_seen ON incidents (status, last_seen DESC);

            CREATE TABLE signals (
                id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                project_id         BIGINT NOT NULL REFERENCES projects (id) ON DELETE CASCADE,
                incident_id        BIGINT REFERENCES incidents (id) ON DELETE CASCADE,
                source             TEXT NOT NULL,
                external_id        TEXT NOT NULL,
                environment        TEXT NOT NULL,
                payload            JSONB NOT NULL,
                commit_sha         TEXT,
                commit_confidence  TEXT CHECK (commit_confidence IN ('exact', 'inferred', 'ambiguous', 'unknown')),
                commit_candidates  JSONB NOT NULL DEFAULT '[]',
                occurred_at        TIMESTAMPTZ NOT NULL,
                received_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
                processed_at       TIMESTAMPTZ
            );
            -- A webhook delivered twice is stored once.
            CREATE UNIQUE INDEX signals_once ON signals (project_id, source, external_id);
            CREATE INDEX signals_by_incident ON signals (incident_id, occurred_at DESC);
            CREATE INDEX signals_unprocessed ON signals (id) WHERE processed_at IS NULL;
            CREATE INDEX signals_by_age ON signals (received_at);

            CREATE TABLE notifications (
                id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                incident_id  BIGINT NOT NULL REFERENCES incidents (id) ON DELETE CASCADE,
                channel      TEXT NOT NULL,
                reason       TEXT NOT NULL CHECK (reason IN ('new', 'regression')),
                status       TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'sent', 'failed')),
                attempts     INT NOT NULL DEFAULT 0,
                last_error   TEXT,
                created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
                sent_at      TIMESTAMPTZ,
                UNIQUE (incident_id, channel)
            );
            CREATE INDEX notifications_pending ON notifications (id) WHERE status = 'pending';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE notifications, signals, incidents, deployments, projects');
    }
};
