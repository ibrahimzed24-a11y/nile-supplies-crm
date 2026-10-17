-- SOP-01 step 2: approved supplier list used for the automatic anonymous RFQ, and the
-- Awaiting Supplier Pricing status. Additive only; no rows are changed or removed.

CREATE TABLE IF NOT EXISTS suppliers_avl (
  id           bigserial PRIMARY KEY,
  supplier_id  bigint REFERENCES suppliers(id),
  company_name text,
  email        text NOT NULL CHECK (email ~* '^[^@\s]+@[^@\s]+\.[^@\s]+$'),
  category     text NOT NULL,
  country      text NOT NULL DEFAULT 'Egypt',
  is_active    boolean NOT NULL DEFAULT true,
  notes        text,
  created_at   timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS suppliers_avl_email_category_key ON suppliers_avl (lower(email), category);
CREATE INDEX IF NOT EXISTS suppliers_avl_match_idx ON suppliers_avl (category, country) WHERE is_active;

ALTER TABLE inquiries DROP CONSTRAINT IF EXISTS inquiries_status_check;
ALTER TABLE inquiries ADD CONSTRAINT inquiries_status_check
  CHECK (status IN ('new', 'awaiting_supplier_pricing', 'quoting', 'quoted', 'won', 'lost', 'closed'));

ALTER TABLE email_dispatches DROP CONSTRAINT IF EXISTS email_dispatches_kind_check;
ALTER TABLE email_dispatches ADD CONSTRAINT email_dispatches_kind_check
  CHECK (kind IN ('weekly_qc', 'post_delivery', 'supplier_rfq'));

-- Category must match the website form exactly: Fresh Produce, Frozen Goods, Dry Goods, Beverages,
-- Multiple Categories. Example:
-- INSERT INTO suppliers_avl (company_name, email, category) VALUES ('Example Farms', 'sales@example.com', 'Fresh Produce');
