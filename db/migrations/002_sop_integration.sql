-- SOP integration: stored files (Vercel Blob), quotes with proforma invoices, order delivery
-- time, idempotent API inquiries and a log of automated emails.
-- Additive only and safe to run more than once: nothing is dropped, rewritten or deleted.

-- POST /api/inquiries: a repeated request with the same Idempotency-Key returns the first inquiry.
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS idempotency_key TEXT UNIQUE;

-- Set when an order reaches 'Delivered'; drives the post-delivery check (SOP-07).
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivered_at TIMESTAMPTZ;
CREATE INDEX IF NOT EXISTS orders_delivered_at_idx ON orders (delivered_at);

-- Files kept in Vercel Blob. blob_url is never sent to the browser: downloads go through
-- the authenticated /api/attachments/[id] route, which serves original_filename.
CREATE TABLE IF NOT EXISTS attachments (
  id BIGSERIAL PRIMARY KEY,
  entity_type TEXT NOT NULL CHECK (entity_type IN ('inquiry', 'order')),
  entity_id BIGINT NOT NULL,
  document_type TEXT NOT NULL,
  original_filename TEXT NOT NULL,
  content_type TEXT,
  size_bytes BIGINT NOT NULL CHECK (size_bytes >= 0),
  blob_url TEXT NOT NULL,
  blob_pathname TEXT NOT NULL,
  idempotency_key TEXT UNIQUE,
  uploaded_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS attachments_entity_idx ON attachments (entity_type, entity_id);

-- SOP-01 step 3-4: base prices, freight and margin, and the proforma invoice generated from them.
CREATE TABLE IF NOT EXISTS quotes (
  id BIGSERIAL PRIMARY KEY,
  inquiry_id BIGINT NOT NULL REFERENCES inquiries(id),
  reference TEXT NOT NULL UNIQUE,
  idempotency_key TEXT NOT NULL UNIQUE,
  currency TEXT NOT NULL DEFAULT 'USD',
  line_items JSONB NOT NULL,
  base_subtotal NUMERIC(14, 2) NOT NULL,
  margin_percent NUMERIC(6, 2) NOT NULL,
  margin_amount NUMERIC(14, 2) NOT NULL,
  freight NUMERIC(14, 2) NOT NULL,
  total NUMERIC(14, 2) NOT NULL,
  valid_until DATE,
  lead_time TEXT,
  notes TEXT,
  attachment_id BIGINT REFERENCES attachments(id),
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS quotes_inquiry_idx ON quotes (inquiry_id);

-- One row per automated email and period. The unique key is claimed before sending,
-- so a re-run or an overlapping cron call never sends the same email twice.
CREATE TABLE IF NOT EXISTS email_dispatches (
  id BIGSERIAL PRIMARY KEY,
  kind TEXT NOT NULL CHECK (kind IN ('weekly_qc', 'post_delivery')),
  entity_type TEXT NOT NULL CHECK (entity_type IN ('inquiry', 'order')),
  entity_id BIGINT NOT NULL,
  period TEXT NOT NULL DEFAULT '',
  recipient TEXT,
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'sent', 'failed')),
  attempts INTEGER NOT NULL DEFAULT 1,
  provider_id TEXT,
  error TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (kind, entity_type, entity_id, period)
);
