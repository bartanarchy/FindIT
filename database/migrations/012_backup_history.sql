-- Backup & restore history now lives in Supabase (not in files on the computer / hosting).
-- Safe to run more than once. The app also creates these tables by itself on first use,
-- so running this file by hand is optional (e.g. paste it in Supabase > SQL Editor).
--
-- IMPORTANT: these two tables are NOT part of a backup and are NOT touched by a restore
-- (app/backup/PhpDump.php skips them). A restore therefore never rolls the history back.

CREATE TABLE IF NOT EXISTS public.backup_history (
    id               text PRIMARY KEY,                 -- e.g. 20261203-203623-a1b2
    type             text        NOT NULL,             -- manual | daily | pre-restore
    trigger          text,                             -- dashboard | cli | task | restore
    requested_by     text,
    status           text        NOT NULL,             -- RUNNING | SUCCESS | PARTIAL_SUCCESS | FAILED
    engine           text,                             -- php | pg_dump
    file             text,                             -- daily/findit_2026-12-03_203623.dump
    size_bytes       bigint,
    sha256           text,
    validation       text,                             -- PASSED | FAILED | NOT_RUN
    remote_status    text,                             -- SUCCESS | FAILED | NOT_CONFIGURED ...
    remote_location  text,
    table_counts     jsonb,
    message          text,
    started_at       timestamptz NOT NULL,
    finished_at      timestamptz,
    file_deleted_at  timestamptz,
    data             jsonb       NOT NULL              -- the complete record
);

CREATE TABLE IF NOT EXISTS public.restore_history (
    id               text PRIMARY KEY,
    mode             text        NOT NULL,             -- main | test
    status           text        NOT NULL,             -- RUNNING | SUCCESS | FAILED | REFUSED
    file             text,
    source           text,                             -- remote | local
    requested_by     text,
    channel          text,                             -- web | terminal
    run_id           text,                             -- backup_history.id of the file that was restored
    old_database     text,
    safety_backup    text,
    counts           jsonb,
    error            text,
    started_at       timestamptz NOT NULL,
    finished_at      timestamptz,
    data             jsonb       NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_backup_history_started  ON public.backup_history  (started_at DESC);
CREATE INDEX IF NOT EXISTS idx_restore_history_started ON public.restore_history (started_at DESC);

-- Supabase exposes every table in "public" through its REST API. Switch RLS on without any
-- policy: the anon / authenticated keys can read nothing; the app's own login still can.
ALTER TABLE public.backup_history  ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.restore_history ENABLE ROW LEVEL SECURITY;

-- The old, unused table (nothing in the code writes to it). Drop it when you are ready:
--   DROP TABLE IF EXISTS public.backup_run;
