-- Upgrade hardening (post-audit). Additive only; safe to run more than once and safe to run
-- in any order relative to older migrations (it re-asserts the current constraint state last).

-- Login throttling for /login. lib/rate-limit.ts writes one row per failed attempt for the
-- attempted email and for the client IP, and refuses sign-in while either counter is at its limit.
CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGSERIAL PRIMARY KEY,
  scope TEXT NOT NULL CHECK (scope IN ('email', 'ip')),
  key TEXT NOT NULL,
  attempted_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS login_attempts_key_idx ON login_attempts (scope, key, attempted_at);
CREATE INDEX IF NOT EXISTS login_attempts_attempted_idx ON login_attempts (attempted_at);

-- Foreign-key lookups: every list page joins child rows to these parents.
CREATE INDEX IF NOT EXISTS inquiries_buyer_idx ON inquiries (buyer_id);
CREATE INDEX IF NOT EXISTS orders_inquiry_idx ON orders (inquiry_id);
CREATE INDEX IF NOT EXISTS orders_buyer_idx ON orders (buyer_id);
CREATE INDEX IF NOT EXISTS orders_supplier_idx ON orders (supplier_id);
CREATE INDEX IF NOT EXISTS quotes_inquiry_supplier_idx ON quotes (supplier_id) WHERE supplier_id IS NOT NULL;

-- Re-assert the current constraint state. Older migrations each DROP + ADD the same constraint
-- names with narrower enum lists, so running an old migration after a newer one could silently
-- narrow what the app may write; this file is the last statement and makes the final state
-- canonical again.
ALTER TABLE inquiries DROP CONSTRAINT IF EXISTS inquiries_status_check;
ALTER TABLE inquiries ADD CONSTRAINT inquiries_status_check
  CHECK (status IN ('new', 'awaiting_supplier_pricing', 'quoting', 'quoted', 'Marked Up & Ready', 'won', 'lost', 'closed'));

ALTER TABLE email_dispatches DROP CONSTRAINT IF EXISTS email_dispatches_kind_check;
ALTER TABLE email_dispatches ADD CONSTRAINT email_dispatches_kind_check
  CHECK (kind IN ('weekly_qc', 'post_delivery', 'supplier_rfq', 'supplier_quote_link', 'quote_pi', 'supplier_po', 'inbound_quote', 'buyer_outreach'));

-- Kept in step with 011: re-running this file must not drop the buyer outreach kind.
ALTER TABLE email_dispatches DROP CONSTRAINT IF EXISTS email_dispatches_entity_type_check;
ALTER TABLE email_dispatches ADD CONSTRAINT email_dispatches_entity_type_check
  CHECK (entity_type IN ('inquiry', 'order', 'buyer'));

ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_shipment_stage_check;
ALTER TABLE orders ADD CONSTRAINT orders_shipment_stage_check
  CHECK (shipment_stage IN ('Deposit Received', 'PO Issued', 'In Production', 'QC Passed', 'Shipped', 'Delivered'));
