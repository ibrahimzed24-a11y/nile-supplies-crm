-- System design hardening (CRM audit, 26 Oct 2026). Additive and safe to run more than once:
-- no row is deleted, no column is dropped and no existing constraint is narrowed.

-- 1. Login throttling. 010 defines this table but it never reached production, so
-- lib/rate-limit.ts failed open on every attempt. Same definition as 010.
CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGSERIAL PRIMARY KEY,
  scope TEXT NOT NULL CHECK (scope IN ('email', 'ip')),
  key TEXT NOT NULL,
  attempted_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS login_attempts_key_idx ON login_attempts (scope, key, attempted_at);
CREATE INDEX IF NOT EXISTS login_attempts_attempted_idx ON login_attempts (attempted_at);

-- 2. Fixed-window rate limits for API routes (lib/rate-limit.ts allowHit).
CREATE TABLE IF NOT EXISTS rate_limit_hits (
  id BIGSERIAL PRIMARY KEY,
  bucket TEXT NOT NULL,
  key TEXT NOT NULL,
  hit_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS rate_limit_hits_key_idx ON rate_limit_hits (bucket, key, hit_at);

-- 3. Audit log: who did what to which record, and how it ended. Append-only (lib/audit.ts).
CREATE TABLE IF NOT EXISTS audit_log (
  id BIGSERIAL PRIMARY KEY,
  actor TEXT,
  action TEXT NOT NULL,
  entity_type TEXT,
  entity_id BIGINT,
  outcome TEXT NOT NULL DEFAULT 'ok' CHECK (outcome IN ('ok', 'refused', 'error')),
  detail JSONB,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS audit_log_entity_idx ON audit_log (entity_type, entity_id);
CREATE INDEX IF NOT EXISTS audit_log_created_idx ON audit_log (created_at);
CREATE INDEX IF NOT EXISTS audit_log_problems_idx ON audit_log (created_at) WHERE outcome <> 'ok';

-- 4. Buyer deduplication without deleting anything. A duplicate contact keeps its row and points
-- at the record it duplicates (the one already contacted, else the oldest); one live,
-- non-duplicate row per inbox is enforced from here on.
ALTER TABLE buyers ADD COLUMN IF NOT EXISTS duplicate_of BIGINT REFERENCES buyers(id) ON DELETE SET NULL;
UPDATE buyers d SET duplicate_of = k.id, updated_at = now()
FROM (
  SELECT DISTINCT ON (lower(email)) id, lower(email) AS e
  FROM buyers WHERE email IS NOT NULL AND NOT is_test
  ORDER BY lower(email), (outreach_status IS NULL), id
) k
WHERE lower(d.email) = k.e AND d.id <> k.id AND NOT d.is_test AND d.duplicate_of IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS buyers_live_email_uniq ON buyers (lower(email))
  WHERE email IS NOT NULL AND NOT is_test AND duplicate_of IS NULL;
CREATE INDEX IF NOT EXISTS buyers_outreach_idx ON buyers (outreach_status) WHERE NOT is_test;

-- 5. Domain constraints on buyers. Every current row already satisfies both.
ALTER TABLE buyers DROP CONSTRAINT IF EXISTS buyers_email_format_check;
ALTER TABLE buyers ADD CONSTRAINT buyers_email_format_check
  CHECK (email IS NULL OR email ~ '^[^@\s]+@[^@\s]+\.[^@\s]+$');
ALTER TABLE buyers DROP CONSTRAINT IF EXISTS buyers_outreach_status_check;
ALTER TABLE buyers ADD CONSTRAINT buyers_outreach_status_check
  CHECK (outreach_status IS NULL OR outreach_status IN ('Ready for Outreach', 'Outreach - Email 1 Sent', 'Outreach - Email 2 Sent',
    'Outreach - Email 3 Sent', 'Outreach - Email 4 Sent', 'Replied', 'Do Not Contact') OR outreach_status ~ '^Sending Email [1-4]$');

-- 6. Idempotent email sends: a caller-supplied key claims one row, and a repeat with the same key
-- gets the first result back instead of a second email.
ALTER TABLE email_dispatches ADD COLUMN IF NOT EXISTS idempotency_key TEXT;
ALTER TABLE email_dispatches ADD COLUMN IF NOT EXISTS created_by TEXT;
CREATE UNIQUE INDEX IF NOT EXISTS email_dispatches_idempotency_key_idx ON email_dispatches (idempotency_key) WHERE idempotency_key IS NOT NULL;
CREATE INDEX IF NOT EXISTS email_dispatches_status_idx ON email_dispatches (status, kind, updated_at);
CREATE INDEX IF NOT EXISTS email_dispatches_recipient_idx ON email_dispatches (kind, lower(recipient));
