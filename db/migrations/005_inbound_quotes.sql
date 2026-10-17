-- Inbound supplier replies (Resend email.received), 7% marked-up quotes and buyer approval of those quotes.
-- Additive only; no rows are changed or removed. Safe to run more than once.

-- One row per received email. The unique Resend id is claimed before any work, so a webhook retry
-- or a duplicate delivery is never processed twice; only a failed or stale attempt is retried.
CREATE TABLE IF NOT EXISTS inbound_emails (
  id BIGSERIAL PRIMARY KEY,
  resend_email_id TEXT NOT NULL UNIQUE,
  webhook_id TEXT,
  inquiry_id BIGINT REFERENCES inquiries(id) ON DELETE SET NULL,
  matched_by TEXT CHECK (matched_by IN ('reference', 'in_reply_to')),
  status TEXT NOT NULL DEFAULT 'processing' CHECK (status IN ('processing', 'quoted', 'held', 'failed', 'ignored')),
  detail TEXT,
  attempts INTEGER NOT NULL DEFAULT 1,
  quote_id BIGINT REFERENCES quotes(id),
  received_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS inbound_emails_inquiry_idx ON inbound_emails (inquiry_id);

-- Quotes built from a supplier email carry their own buyer approval link (only the SHA-256 is stored).
ALTER TABLE quotes ADD COLUMN IF NOT EXISTS source TEXT;
ALTER TABLE quotes ADD COLUMN IF NOT EXISTS supplier_id BIGINT REFERENCES suppliers(id);
ALTER TABLE quotes ADD COLUMN IF NOT EXISTS approval_token_hash TEXT UNIQUE CHECK (approval_token_hash ~ '^[0-9a-f]{64}$');
ALTER TABLE quotes ADD COLUMN IF NOT EXISTS approval_expires_at TIMESTAMPTZ;
ALTER TABLE quotes ADD COLUMN IF NOT EXISTS approved_at TIMESTAMPTZ;
ALTER TABLE quotes ADD COLUMN IF NOT EXISTS sent_at TIMESTAMPTZ;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS quote_id BIGINT UNIQUE REFERENCES quotes(id);

-- SMTP Message-ID of each sent RFQ, matched against a supplier reply's In-Reply-To / References.
ALTER TABLE email_dispatches ADD COLUMN IF NOT EXISTS message_id TEXT;
CREATE INDEX IF NOT EXISTS email_dispatches_message_id_idx ON email_dispatches (lower(message_id)) WHERE message_id IS NOT NULL;

ALTER TABLE inquiries DROP CONSTRAINT IF EXISTS inquiries_status_check;
ALTER TABLE inquiries ADD CONSTRAINT inquiries_status_check
  CHECK (status IN ('new', 'awaiting_supplier_pricing', 'quoting', 'quoted', 'Marked Up & Ready', 'won', 'lost', 'closed'));

ALTER TABLE email_dispatches DROP CONSTRAINT IF EXISTS email_dispatches_kind_check;
ALTER TABLE email_dispatches ADD CONSTRAINT email_dispatches_kind_check
  CHECK (kind IN ('weekly_qc', 'post_delivery', 'supplier_rfq', 'supplier_quote_link', 'quote_pi', 'supplier_po', 'inbound_quote'));
