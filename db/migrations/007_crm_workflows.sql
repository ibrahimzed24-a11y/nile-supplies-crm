-- CRM workflows: test records, inquiry de-duplication, 24 h / 48 h SLA, enforced status transitions with
-- history, supplier offers for multi-supplier comparison, order stage history, ETA and temperature logs,
-- stored alerts and a workflow switchboard. Additive only and safe to run more than once: no row is
-- deleted and no existing value is changed, except that each inquiry gets a 24 h first-response deadline
-- (created_at + 24 h).

-- Isolated test records. Test rows only ever match other test rows and are never emailed.
ALTER TABLE buyers ADD COLUMN IF NOT EXISTS is_test BOOLEAN NOT NULL DEFAULT false;
ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS is_test BOOLEAN NOT NULL DEFAULT false;
ALTER TABLE suppliers_avl ADD COLUMN IF NOT EXISTS is_test BOOLEAN NOT NULL DEFAULT false;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS is_test BOOLEAN NOT NULL DEFAULT false;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS is_test BOOLEAN NOT NULL DEFAULT false;

-- Intake de-duplication: the same buyer, category and request within 7 days is one inquiry.
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS dedup_hash TEXT;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS duplicate_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS last_duplicate_at TIMESTAMPTZ;
CREATE INDEX IF NOT EXISTS inquiries_dedup_idx ON inquiries (dedup_hash, created_at) WHERE dedup_hash IS NOT NULL;

-- SLA: 24 h to the first response (the inquiry leaves New), 48 h to the buyer quote (sla_deadline).
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS first_response_deadline TIMESTAMPTZ;
UPDATE inquiries SET first_response_deadline = created_at + interval '24 hours' WHERE first_response_deadline IS NULL;
ALTER TABLE inquiries ALTER COLUMN first_response_deadline SET DEFAULT (now() + interval '24 hours');
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS first_response_at TIMESTAMPTZ;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS status_changed_at TIMESTAMPTZ;

-- A suppressed email (test mode or a test recipient) is final, like a sent one.
ALTER TABLE email_dispatches DROP CONSTRAINT IF EXISTS email_dispatches_status_check;
ALTER TABLE email_dispatches ADD CONSTRAINT email_dispatches_status_check
  CHECK (status IN ('pending', 'sent', 'failed', 'suppressed'));

-- Workflow switchboard. A workflow is off until an admin activates it on /workflows.
CREATE TABLE IF NOT EXISTS crm_workflows (
  key TEXT PRIMARY KEY,
  label TEXT NOT NULL,
  enabled BOOLEAN NOT NULL DEFAULT false,
  activated_at TIMESTAMPTZ,
  activated_by TEXT,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
INSERT INTO crm_workflows (key, label) VALUES
  ('intake_dedup', 'Inquiry intake and de-duplication'),
  ('sla_tracking', '24 h and 48 h SLA tracking with dashboard alerts'),
  ('status_transitions', 'Inquiry status transitions'),
  ('supplier_matching', 'Supplier matching and bilingual RFQ preparation'),
  ('quote_comparison', 'Quote intake and multi-supplier comparison'),
  ('buyer_notifications', 'Buyer quote notifications'),
  ('order_tracking', 'Order creation and milestone tracking'),
  ('logistics_records', 'ETA and temperature-log records'),
  ('compliance_alerts', 'Certification-expiry and low-supplier-coverage alerts')
ON CONFLICT (key) DO NOTHING;

-- Every workflow run, test and failure, for the audit trail.
CREATE TABLE IF NOT EXISTS crm_workflow_log (
  id BIGSERIAL PRIMARY KEY,
  workflow TEXT NOT NULL,
  outcome TEXT NOT NULL CHECK (outcome IN ('ok', 'failed', 'skipped', 'info')),
  detail TEXT,
  entity_type TEXT,
  entity_id BIGINT,
  is_test BOOLEAN NOT NULL DEFAULT false,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS crm_workflow_log_created_idx ON crm_workflow_log (created_at DESC);

CREATE TABLE IF NOT EXISTS inquiry_status_history (
  id BIGSERIAL PRIMARY KEY,
  inquiry_id BIGINT NOT NULL REFERENCES inquiries(id) ON DELETE CASCADE,
  from_status TEXT,
  to_status TEXT NOT NULL,
  changed_by TEXT,
  changed_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS inquiry_status_history_inquiry_idx ON inquiry_status_history (inquiry_id, changed_at);

-- Allowed inquiry status changes. Covers every automatic change the CRM already makes.
CREATE OR REPLACE FUNCTION crm_inquiry_transition_allowed(f TEXT, t TEXT) RETURNS BOOLEAN
LANGUAGE sql IMMUTABLE AS $f$
  SELECT f IS NOT DISTINCT FROM t OR CASE f
    WHEN 'new' THEN t IN ('awaiting_supplier_pricing', 'quoting', 'quoted', 'Marked Up & Ready', 'lost', 'closed')
    WHEN 'awaiting_supplier_pricing' THEN t IN ('quoting', 'quoted', 'Marked Up & Ready', 'lost', 'closed')
    WHEN 'quoting' THEN t IN ('awaiting_supplier_pricing', 'quoted', 'Marked Up & Ready', 'lost', 'closed')
    WHEN 'quoted' THEN t IN ('quoting', 'Marked Up & Ready', 'won', 'lost', 'closed')
    WHEN 'Marked Up & Ready' THEN t IN ('quoting', 'quoted', 'won', 'lost', 'closed')
    WHEN 'won' THEN t IN ('closed')
    WHEN 'lost' THEN t IN ('new', 'closed')
    WHEN 'closed' THEN false
    ELSE true
  END
$f$;

CREATE OR REPLACE FUNCTION crm_inquiry_status_guard() RETURNS trigger LANGUAGE plpgsql AS $f$
BEGIN
  IF NEW.status IS DISTINCT FROM OLD.status THEN
    IF NOT crm_inquiry_transition_allowed(OLD.status, NEW.status)
       AND EXISTS (SELECT 1 FROM crm_workflows WHERE key = 'status_transitions' AND enabled) THEN
      RAISE EXCEPTION 'Inquiry status cannot change from % to %', OLD.status, NEW.status USING ERRCODE = '23514';
    END IF;
    NEW.status_changed_at := now();
    IF OLD.status = 'new' AND NEW.first_response_at IS NULL THEN
      NEW.first_response_at := now();
    END IF;
    INSERT INTO inquiry_status_history (inquiry_id, from_status, to_status, changed_by)
      VALUES (NEW.id, OLD.status, NEW.status, NULLIF(current_setting('crm.actor', true), ''));
  END IF;
  RETURN NEW;
END
$f$;
DROP TRIGGER IF EXISTS inquiries_status_guard ON inquiries;
CREATE TRIGGER inquiries_status_guard BEFORE UPDATE OF status ON inquiries
  FOR EACH ROW EXECUTE FUNCTION crm_inquiry_status_guard();

-- Supplier offers received for an inquiry (by email, phone or WhatsApp), entered by staff, compared side by side.
CREATE TABLE IF NOT EXISTS supplier_offers (
  id BIGSERIAL PRIMARY KEY,
  inquiry_id BIGINT NOT NULL REFERENCES inquiries(id) ON DELETE CASCADE,
  supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
  currency TEXT NOT NULL DEFAULT 'USD' CHECK (currency ~ '^[A-Z]{3}$'),
  amount NUMERIC(14, 2) NOT NULL CHECK (amount > 0),
  incoterm TEXT NOT NULL CHECK (incoterm IN ('EXW', 'FOB', 'CFR', 'CIF')),
  lead_time_days INTEGER CHECK (lead_time_days BETWEEN 0 AND 365),
  valid_until DATE,
  moq TEXT,
  notes TEXT,
  source TEXT NOT NULL DEFAULT 'email' CHECK (source IN ('email', 'phone', 'whatsapp', 'supplier_link', 'other')),
  selected_at TIMESTAMPTZ,
  is_test BOOLEAN NOT NULL DEFAULT false,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (inquiry_id, supplier_id, incoterm, currency, amount)
);
CREATE INDEX IF NOT EXISTS supplier_offers_inquiry_idx ON supplier_offers (inquiry_id);

-- Order milestones with their time, ETA history and temperature readings.
CREATE TABLE IF NOT EXISTS order_stage_history (
  id BIGSERIAL PRIMARY KEY,
  order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
  from_stage TEXT,
  to_stage TEXT NOT NULL,
  changed_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS order_stage_history_order_idx ON order_stage_history (order_id, changed_at);

CREATE TABLE IF NOT EXISTS order_eta_updates (
  id BIGSERIAL PRIMARY KEY,
  order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
  eta DATE,
  previous_eta DATE,
  source TEXT NOT NULL DEFAULT 'staff' CHECK (source IN ('supplier', 'carrier', 'staff')),
  note TEXT,
  recorded_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS order_eta_updates_order_idx ON order_eta_updates (order_id, created_at);

CREATE TABLE IF NOT EXISTS order_temperature_logs (
  id BIGSERIAL PRIMARY KEY,
  order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
  recorded_at TIMESTAMPTZ NOT NULL,
  temperature_c NUMERIC(5, 2) NOT NULL CHECK (temperature_c BETWEEN -60 AND 60),
  min_c NUMERIC(5, 2),
  max_c NUMERIC(5, 2),
  location TEXT,
  logger_id TEXT,
  note TEXT,
  recorded_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (min_c IS NULL OR max_c IS NULL OR min_c <= max_c)
);
CREATE INDEX IF NOT EXISTS order_temperature_logs_order_idx ON order_temperature_logs (order_id, recorded_at);

CREATE OR REPLACE FUNCTION crm_order_history() RETURNS trigger LANGUAGE plpgsql AS $f$
BEGIN
  IF TG_OP = 'INSERT' THEN
    INSERT INTO order_stage_history (order_id, from_stage, to_stage) VALUES (NEW.id, NULL, NEW.shipment_stage);
    -- An order for a quoted inquiry means the buyer accepted: the inquiry is won.
    IF NEW.inquiry_id IS NOT NULL AND EXISTS (SELECT 1 FROM crm_workflows WHERE key = 'order_tracking' AND enabled) THEN
      UPDATE inquiries SET status = 'won' WHERE id = NEW.inquiry_id AND status IN ('quoted', 'Marked Up & Ready');
    END IF;
    RETURN NEW;
  END IF;
  IF NEW.shipment_stage IS DISTINCT FROM OLD.shipment_stage THEN
    INSERT INTO order_stage_history (order_id, from_stage, to_stage) VALUES (NEW.id, OLD.shipment_stage, NEW.shipment_stage);
  END IF;
  IF NEW.eta IS DISTINCT FROM OLD.eta THEN
    INSERT INTO order_eta_updates (order_id, eta, previous_eta, source, note, recorded_by) VALUES (
      NEW.id, NEW.eta, OLD.eta,
      COALESCE(NULLIF(current_setting('crm.eta_source', true), ''), 'staff'),
      NULLIF(current_setting('crm.eta_note', true), ''),
      NULLIF(current_setting('crm.actor', true), ''));
  END IF;
  RETURN NEW;
END
$f$;
DROP TRIGGER IF EXISTS orders_history ON orders;
CREATE TRIGGER orders_history AFTER INSERT OR UPDATE OF shipment_stage, eta ON orders
  FOR EACH ROW EXECUTE FUNCTION crm_order_history();

-- Alerts found by /api/cron/alerts (daily) or "Refresh alerts" on /workflows. One row per open issue.
CREATE TABLE IF NOT EXISTS crm_alerts (
  id BIGSERIAL PRIMARY KEY,
  kind TEXT NOT NULL CHECK (kind IN ('sla_24h', 'sla_48h', 'cert_expiring', 'cert_expired', 'low_coverage',
                                     'eta_overdue', 'temperature_excursion')),
  entity_key TEXT NOT NULL,
  href TEXT,
  detail TEXT NOT NULL,
  is_test BOOLEAN NOT NULL DEFAULT false,
  first_seen_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  last_seen_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  resolved_at TIMESTAMPTZ,
  acknowledged_at TIMESTAMPTZ,
  acknowledged_by TEXT,
  UNIQUE (kind, entity_key)
);
CREATE INDEX IF NOT EXISTS crm_alerts_open_idx ON crm_alerts (kind) WHERE resolved_at IS NULL;
