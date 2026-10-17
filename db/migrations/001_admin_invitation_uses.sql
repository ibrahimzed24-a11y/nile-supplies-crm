-- Admin sign-up: one row per consumed invitation code. Safe to run more than once.
-- The code itself is never stored. code_fingerprint is an HMAC of it (keyed with AUTH_SECRET),
-- and the primary key makes each invitation single use.
CREATE TABLE IF NOT EXISTS admin_invitation_uses (
  code_fingerprint TEXT PRIMARY KEY,
  consumed_by TEXT NOT NULL,
  consumed_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
