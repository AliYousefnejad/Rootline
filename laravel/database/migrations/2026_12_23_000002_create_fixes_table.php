<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Automatic fixes are on when `fix_test` is set.
            ALTER TABLE projects
                ADD COLUMN fix_image           TEXT,
                ADD COLUMN fix_setup           TEXT,
                ADD COLUMN fix_test            TEXT,
                ADD COLUMN fix_branch          TEXT,
                ADD COLUMN fix_credential_ref  TEXT;

            CREATE TABLE fixes (
                id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                project_id     BIGINT NOT NULL REFERENCES projects (id) ON DELETE CASCADE,
                -- One try per incident. A regression is a new incident, so it gets a new try.
                incident_id    BIGINT NOT NULL UNIQUE REFERENCES incidents (id) ON DELETE CASCADE,
                status         TEXT NOT NULL DEFAULT 'waiting' CHECK (status IN
                    ('waiting', 'running', 'review', 'merged', 'worked', 'no_help', 'closed', 'no_fix', 'error')),
                base_sha       TEXT,
                branch         TEXT,
                request_number BIGINT,
                request_url    TEXT,
                merge_sha      TEXT,
                cause          TEXT,
                summary        TEXT,
                diff           TEXT,
                model          TEXT,
                input_tokens   BIGINT NOT NULL DEFAULT 0,
                output_tokens  BIGINT NOT NULL DEFAULT 0,
                created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
                started_at     TIMESTAMPTZ,
                finished_at    TIMESTAMPTZ
            );
            CREATE INDEX fixes_by_day ON fixes (project_id, created_at);
            CREATE INDEX fixes_to_follow ON fixes (id) WHERE status IN ('waiting', 'running', 'review', 'merged');

            ALTER TABLE notifications
                DROP CONSTRAINT notifications_reason_check,
                DROP CONSTRAINT notifications_incident_id_channel_key,
                ADD CONSTRAINT notifications_reason_check CHECK (reason IN ('new', 'regression', 'fix')),
                ADD CONSTRAINT notifications_once UNIQUE (incident_id, channel, reason);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM notifications WHERE reason = 'fix';
            ALTER TABLE notifications
                DROP CONSTRAINT notifications_once,
                DROP CONSTRAINT notifications_reason_check,
                ADD CONSTRAINT notifications_reason_check CHECK (reason IN ('new', 'regression')),
                ADD CONSTRAINT notifications_incident_id_channel_key UNIQUE (incident_id, channel);
            DROP TABLE fixes;
            ALTER TABLE projects DROP COLUMN fix_image, DROP COLUMN fix_setup, DROP COLUMN fix_test,
                DROP COLUMN fix_branch, DROP COLUMN fix_credential_ref;
            SQL);
    }
};
