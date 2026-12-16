<?php

declare(strict_types=1);

namespace EnrolmentSync;

use PDO;

final class Schema
{
    /** Serialises concurrent schema creation. */
    private const SCHEMA_LOCK = 7243001;

    public static function ensure(PDO $pdo): void
    {
        $inTx = $pdo->inTransaction();
        if (!$inTx) {
            $pdo->beginTransaction();
        }
        $pdo->exec('SELECT pg_advisory_xact_lock(' . self::SCHEMA_LOCK . ')');
        $pdo->exec(self::ddl());
        if (!$inTx) {
            $pdo->commit();
        }
    }

    public static function ddl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS people (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    email TEXT NOT NULL,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    names_source_updated_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT people_email_key UNIQUE (email),
    CONSTRAINT people_email_normalised CHECK (email = lower(btrim(email)))
);

CREATE TABLE IF NOT EXISTS enrolments (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    person_id BIGINT NOT NULL REFERENCES people (id) ON DELETE CASCADE,
    course_code TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('active', 'suspended')),
    source_updated_at TIMESTAMPTZ NOT NULL,
    sync_rev TEXT NOT NULL DEFAULT '80bf0e70',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT enrolments_person_course_key UNIQUE (person_id, course_code),
    CONSTRAINT enrolments_period_valid CHECK (ends_at >= starts_at)
);

CREATE TABLE IF NOT EXISTS import_batches (
    id UUID PRIMARY KEY,
    filename TEXT NOT NULL,
    stored_path TEXT NOT NULL,
    sha256 TEXT NOT NULL,
    header JSONB NOT NULL,
    prune BOOLEAN NOT NULL,
    summary JSONB NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Staging area for one import run. UNLOGGED: it is scratch data that can be rebuilt from the file.
CREATE UNLOGGED TABLE IF NOT EXISTS import_rows (
    batch_id UUID NOT NULL,
    line INTEGER NOT NULL,
    file_line INTEGER NOT NULL,
    email TEXT,
    first_name TEXT,
    last_name TEXT,
    course_code TEXT,
    role TEXT,
    status TEXT,
    starts_at TIMESTAMPTZ,
    ends_at TIMESTAMPTZ,
    source_updated_at TIMESTAMPTZ,
    raw JSONB NOT NULL,
    action TEXT,
    reason TEXT,
    detail TEXT,
    name_winner BOOLEAN NOT NULL DEFAULT false,
    staged_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (batch_id, line)
);
CREATE INDEX IF NOT EXISTS import_rows_key_idx ON import_rows (batch_id, email, course_code);
SQL;
    }
}
