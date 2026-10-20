-- Reports & Actions: internal tasks queued from /reports. Additive only and safe to run more than once.
-- Nothing is sent from here: a queued action is a to-do on the record until someone marks it done.
CREATE TABLE IF NOT EXISTS crm_report_actions (
  id BIGSERIAL PRIMARY KEY,
  entity_type TEXT NOT NULL CHECK (entity_type IN ('inquiry', 'order')),
  entity_id BIGINT NOT NULL,
  stage TEXT NOT NULL,
  action TEXT NOT NULL CHECK (action IN ('send_rfqs', 'ping_supplier', 'build_table', 'request_deposit', 'notify_buyer')),
  status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'done')),
  is_test BOOLEAN NOT NULL DEFAULT false,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  done_by TEXT,
  done_at TIMESTAMPTZ
);
-- One open task per record and action: a second click is recognised as a duplicate.
CREATE UNIQUE INDEX IF NOT EXISTS crm_report_actions_open_uniq ON crm_report_actions (entity_type, entity_id, action) WHERE status = 'open';
CREATE INDEX IF NOT EXISTS crm_report_actions_created_idx ON crm_report_actions (created_at DESC);
