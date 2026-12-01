-- Student first-time onboarding guide completion timestamp.
-- NULL = guide has not been completed/dismissed yet (auto-opens on first visit).
-- Safe to run more than once.

BEGIN;

ALTER TABLE public."User"
    ADD COLUMN IF NOT EXISTS onboarding_completed_at TIMESTAMPTZ NULL;

COMMIT;