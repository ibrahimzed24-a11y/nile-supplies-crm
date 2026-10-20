-- Outreach tracking on buyers and follow-up tasks. Safe to re-run.
ALTER TABLE buyers ADD COLUMN IF NOT EXISTS outreach_status TEXT;
ALTER TABLE buyers ADD COLUMN IF NOT EXISTS last_contact_date DATE;

CREATE TABLE IF NOT EXISTS buyer_tasks (
  id BIGSERIAL PRIMARY KEY,
  buyer_id BIGINT NOT NULL REFERENCES buyers(id) ON DELETE CASCADE,
  title TEXT NOT NULL,
  due_date DATE NOT NULL,
  status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'done')),
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  completed_at TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS buyer_tasks_open_idx ON buyer_tasks (status, due_date);
