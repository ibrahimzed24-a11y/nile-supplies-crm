-- Supplier quote links, supplier quotes with buyer approval, and the Deposit Received stage.
-- Additive only and safe to run more than once: nothing is dropped from the data or deleted.

-- One link per (inquiry, supplier) request. Only the SHA-256 of the UUID token is stored, so the
-- database never holds a usable link. A link is single-use (used_at) and expires (expires_at).
CREATE TABLE IF NOT EXISTS supplier_quote_links (
  id BIGSERIAL PRIMARY KEY,
  inquiry_id BIGINT NOT NULL REFERENCES inquiries(id),
  supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
  token_hash TEXT NOT NULL UNIQUE CHECK (token_hash ~ '^[0-9a-f]{64}$'),
  expires_at TIMESTAMPTZ NOT NULL,
  used_at TIMESTAMPTZ,
  revoked_at TIMESTAMPTZ,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS supplier_quote_links_inquiry_idx ON supplier_quote_links (inquiry_id);

-- The supplier's price for an inquiry, saved once (one per inquiry, one per link), the buyer price
-- derived from it, the proforma invoice and the buyer's single-use approval token (hashed).
CREATE TABLE IF NOT EXISTS supplier_quotes (
  id BIGSERIAL PRIMARY KEY,
  inquiry_id BIGINT NOT NULL UNIQUE REFERENCES inquiries(id),
  supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
  link_id BIGINT NOT NULL UNIQUE REFERENCES supplier_quote_links(id),
  currency TEXT NOT NULL DEFAULT 'USD',
  base_price NUMERIC(14, 2) NOT NULL CHECK (base_price > 0),
  freight_percent NUMERIC(6, 2) NOT NULL,
  freight NUMERIC(14, 2) NOT NULL,
  markup_percent NUMERIC(6, 2) NOT NULL,
  markup_amount NUMERIC(14, 2) NOT NULL,
  total NUMERIC(14, 2) NOT NULL,
  lead_time TEXT NOT NULL,
  validity_days INTEGER NOT NULL CHECK (validity_days BETWEEN 1 AND 90),
  valid_until DATE NOT NULL,
  pi_reference TEXT UNIQUE,
  pi_attachment_id BIGINT REFERENCES attachments(id),
  pi_sent_at TIMESTAMPTZ,
  approval_token_hash TEXT UNIQUE CHECK (approval_token_hash ~ '^[0-9a-f]{64}$'),
  approval_expires_at TIMESTAMPTZ,
  approved_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- One order per approved supplier quote; po_sent_at is set once the PO email is accepted.
ALTER TABLE orders ADD COLUMN IF NOT EXISTS supplier_quote_id BIGINT UNIQUE REFERENCES supplier_quotes(id);
ALTER TABLE orders ADD COLUMN IF NOT EXISTS po_sent_at TIMESTAMPTZ;

ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_shipment_stage_check;
ALTER TABLE orders ADD CONSTRAINT orders_shipment_stage_check
  CHECK (shipment_stage IN ('Deposit Received', 'PO Issued', 'In Production', 'QC Passed', 'Shipped', 'Delivered'));

ALTER TABLE email_dispatches DROP CONSTRAINT IF EXISTS email_dispatches_kind_check;
ALTER TABLE email_dispatches ADD CONSTRAINT email_dispatches_kind_check
  CHECK (kind IN ('weekly_qc', 'post_delivery', 'supplier_rfq', 'supplier_quote_link', 'quote_pi', 'supplier_po'));
