-- VENDRE-MW-02, part 2: workspace_id on every VENDRE record, with indexes.
-- Organizations, contacts, deals, activities, tasks, campaigns, evidence, audit logs and agent runs.
-- Every table but audit_logs has workspace_id NOT NULL, and every link between records is a
-- composite foreign key on (workspace_id, id), so a row can never point at a row in another
-- workspace. Records are archived (archived_at), never deleted. Additive and safe to run more
-- than once. Requires 013. Not applied to any live database by this slice.

BEGIN;

CREATE TABLE IF NOT EXISTS vendre.organizations (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  name TEXT NOT NULL CHECK (length(btrim(name)) BETWEEN 1 AND 200),
  website TEXT,
  -- Lower-case host without www., set by the app from the website (lib/vendre/duplicates.ts domainKey).
  domain TEXT CHECK (domain IS NULL OR domain ~ '^[a-z0-9.-]+\.[a-z]{2,}$'),
  country TEXT,
  name_key TEXT GENERATED ALWAYS AS (lower(btrim(regexp_replace(name, '\s+', ' ', 'g')))) STORED,
  archived_at TIMESTAMPTZ,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (workspace_id, id)
);
CREATE INDEX IF NOT EXISTS organizations_ws_created_idx ON vendre.organizations (workspace_id, created_at DESC);
CREATE INDEX IF NOT EXISTS organizations_ws_name_key_idx ON vendre.organizations (workspace_id, name_key) WHERE archived_at IS NULL;
CREATE INDEX IF NOT EXISTS organizations_ws_domain_idx ON vendre.organizations (workspace_id, domain) WHERE domain IS NOT NULL AND archived_at IS NULL;
-- For cross-workspace duplicate warnings only.
CREATE INDEX IF NOT EXISTS organizations_name_key_idx ON vendre.organizations (name_key) WHERE archived_at IS NULL;
CREATE INDEX IF NOT EXISTS organizations_domain_idx ON vendre.organizations (domain) WHERE domain IS NOT NULL AND archived_at IS NULL;

CREATE TABLE IF NOT EXISTS vendre.contacts (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  organization_id BIGINT,
  full_name TEXT NOT NULL CHECK (length(btrim(full_name)) BETWEEN 1 AND 200),
  email TEXT CHECK (email IS NULL OR email ~ '^[^@\s]+@[^@\s]+\.[^@\s]+$'),
  phone TEXT,
  job_title TEXT,
  email_key TEXT GENERATED ALWAYS AS (NULLIF(lower(btrim(email)), '')) STORED,
  phone_key TEXT GENERATED ALWAYS AS (NULLIF(regexp_replace(coalesce(phone, ''), '[^0-9]', '', 'g'), '')) STORED,
  archived_at TIMESTAMPTZ,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (workspace_id, id),
  FOREIGN KEY (workspace_id, organization_id) REFERENCES vendre.organizations (workspace_id, id)
);
-- One live contact per email inside a workspace. The same email in another workspace is allowed
-- and only raises a warning (vendre.duplicate_warnings).
CREATE UNIQUE INDEX IF NOT EXISTS contacts_ws_email_uniq ON vendre.contacts (workspace_id, email_key) WHERE email_key IS NOT NULL AND archived_at IS NULL;
CREATE INDEX IF NOT EXISTS contacts_ws_created_idx ON vendre.contacts (workspace_id, created_at DESC);
CREATE INDEX IF NOT EXISTS contacts_ws_org_idx ON vendre.contacts (workspace_id, organization_id) WHERE organization_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS contacts_ws_phone_idx ON vendre.contacts (workspace_id, phone_key) WHERE phone_key IS NOT NULL AND archived_at IS NULL;
CREATE INDEX IF NOT EXISTS contacts_email_key_idx ON vendre.contacts (email_key) WHERE email_key IS NOT NULL AND archived_at IS NULL;
CREATE INDEX IF NOT EXISTS contacts_phone_key_idx ON vendre.contacts (phone_key) WHERE phone_key IS NOT NULL AND archived_at IS NULL;

CREATE TABLE IF NOT EXISTS vendre.deals (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  organization_id BIGINT,
  contact_id BIGINT,
  title TEXT NOT NULL CHECK (length(btrim(title)) BETWEEN 1 AND 200),
  stage TEXT NOT NULL DEFAULT 'new' CHECK (stage IN ('new', 'qualified', 'proposal', 'negotiation', 'won', 'lost')),
  amount NUMERIC(14, 2) CHECK (amount IS NULL OR amount >= 0),
  currency CHAR(3) CHECK (currency IS NULL OR currency ~ '^[A-Z]{3}$'),
  owner_email TEXT,
  expected_close_on DATE,
  archived_at TIMESTAMPTZ,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (workspace_id, id),
  FOREIGN KEY (workspace_id, organization_id) REFERENCES vendre.organizations (workspace_id, id),
  FOREIGN KEY (workspace_id, contact_id) REFERENCES vendre.contacts (workspace_id, id)
);
CREATE INDEX IF NOT EXISTS deals_ws_stage_idx ON vendre.deals (workspace_id, stage) WHERE archived_at IS NULL;
CREATE INDEX IF NOT EXISTS deals_ws_owner_idx ON vendre.deals (workspace_id, owner_email) WHERE archived_at IS NULL;
CREATE INDEX IF NOT EXISTS deals_ws_org_idx ON vendre.deals (workspace_id, organization_id) WHERE organization_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS deals_ws_contact_idx ON vendre.deals (workspace_id, contact_id) WHERE contact_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS vendre.campaigns (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  name TEXT NOT NULL CHECK (length(btrim(name)) BETWEEN 1 AND 200),
  channel TEXT NOT NULL DEFAULT 'email' CHECK (channel IN ('email', 'phone', 'linkedin', 'whatsapp', 'other')),
  status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'active', 'paused', 'done')),
  starts_on DATE,
  ends_on DATE,
  archived_at TIMESTAMPTZ,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (workspace_id, id),
  CHECK (ends_on IS NULL OR starts_on IS NULL OR ends_on >= starts_on)
);
CREATE INDEX IF NOT EXISTS campaigns_ws_status_idx ON vendre.campaigns (workspace_id, status) WHERE archived_at IS NULL;

CREATE TABLE IF NOT EXISTS vendre.activities (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  organization_id BIGINT,
  contact_id BIGINT,
  deal_id BIGINT,
  campaign_id BIGINT,
  kind TEXT NOT NULL CHECK (kind IN ('note', 'call', 'email', 'meeting')),
  body TEXT NOT NULL CHECK (length(btrim(body)) BETWEEN 1 AND 20000),
  occurred_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (workspace_id, id),
  FOREIGN KEY (workspace_id, organization_id) REFERENCES vendre.organizations (workspace_id, id),
  FOREIGN KEY (workspace_id, contact_id) REFERENCES vendre.contacts (workspace_id, id),
  FOREIGN KEY (workspace_id, deal_id) REFERENCES vendre.deals (workspace_id, id),
  FOREIGN KEY (workspace_id, campaign_id) REFERENCES vendre.campaigns (workspace_id, id)
);
CREATE INDEX IF NOT EXISTS activities_ws_occurred_idx ON vendre.activities (workspace_id, occurred_at DESC);
CREATE INDEX IF NOT EXISTS activities_ws_contact_idx ON vendre.activities (workspace_id, contact_id) WHERE contact_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS activities_ws_deal_idx ON vendre.activities (workspace_id, deal_id) WHERE deal_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS activities_ws_org_idx ON vendre.activities (workspace_id, organization_id) WHERE organization_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS vendre.tasks (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  organization_id BIGINT,
  contact_id BIGINT,
  deal_id BIGINT,
  title TEXT NOT NULL CHECK (length(btrim(title)) BETWEEN 1 AND 300),
  status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'done', 'cancelled')),
  due_on DATE,
  assignee_email TEXT,
  completed_at TIMESTAMPTZ,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (workspace_id, id),
  FOREIGN KEY (workspace_id, organization_id) REFERENCES vendre.organizations (workspace_id, id),
  FOREIGN KEY (workspace_id, contact_id) REFERENCES vendre.contacts (workspace_id, id),
  FOREIGN KEY (workspace_id, deal_id) REFERENCES vendre.deals (workspace_id, id)
);
CREATE INDEX IF NOT EXISTS tasks_ws_open_due_idx ON vendre.tasks (workspace_id, due_on) WHERE status = 'open';
CREATE INDEX IF NOT EXISTS tasks_ws_assignee_idx ON vendre.tasks (workspace_id, assignee_email) WHERE status = 'open';

-- Evidence: files, links and screenshots that back a record. A stored file's key must start with
-- the workspace id, so private storage paths are scoped per workspace (storage itself is MW-09).
CREATE TABLE IF NOT EXISTS vendre.evidence (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  organization_id BIGINT,
  contact_id BIGINT,
  deal_id BIGINT,
  activity_id BIGINT,
  campaign_id BIGINT,
  kind TEXT NOT NULL CHECK (kind IN ('file', 'link', 'screenshot', 'note')),
  title TEXT NOT NULL CHECK (length(btrim(title)) BETWEEN 1 AND 300),
  storage_key TEXT CHECK (storage_key IS NULL OR storage_key LIKE workspace_id::text || '/%'),
  source_url TEXT,
  sha256 TEXT CHECK (sha256 IS NULL OR sha256 ~ '^[0-9a-f]{64}$'),
  archived_at TIMESTAMPTZ,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (workspace_id, id),
  FOREIGN KEY (workspace_id, organization_id) REFERENCES vendre.organizations (workspace_id, id),
  FOREIGN KEY (workspace_id, contact_id) REFERENCES vendre.contacts (workspace_id, id),
  FOREIGN KEY (workspace_id, deal_id) REFERENCES vendre.deals (workspace_id, id),
  FOREIGN KEY (workspace_id, activity_id) REFERENCES vendre.activities (workspace_id, id),
  FOREIGN KEY (workspace_id, campaign_id) REFERENCES vendre.campaigns (workspace_id, id)
);
CREATE INDEX IF NOT EXISTS evidence_ws_created_idx ON vendre.evidence (workspace_id, created_at DESC);
CREATE INDEX IF NOT EXISTS evidence_ws_deal_idx ON vendre.evidence (workspace_id, deal_id) WHERE deal_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS evidence_ws_contact_idx ON vendre.evidence (workspace_id, contact_id) WHERE contact_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS vendre.agent_runs (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  agent TEXT NOT NULL CHECK (length(btrim(agent)) BETWEEN 1 AND 80),
  purpose TEXT NOT NULL CHECK (length(btrim(purpose)) BETWEEN 1 AND 500),
  status TEXT NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'succeeded', 'failed', 'cancelled')),
  requested_by TEXT,
  started_at TIMESTAMPTZ,
  finished_at TIMESTAMPTZ,
  summary JSONB NOT NULL DEFAULT '{}'::jsonb,
  error TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (workspace_id, id)
);
CREATE INDEX IF NOT EXISTS agent_runs_ws_created_idx ON vendre.agent_runs (workspace_id, created_at DESC);
CREATE INDEX IF NOT EXISTS agent_runs_ws_live_idx ON vendre.agent_runs (workspace_id, status) WHERE status IN ('queued', 'running');

-- Audit log. workspace_id is NULL only for a refusal that names no real workspace (an unknown
-- or malformed id), so a probe for other workspaces is still recorded.
CREATE TABLE IF NOT EXISTS vendre.audit_logs (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID REFERENCES vendre.workspaces(id),
  actor TEXT,
  action TEXT NOT NULL,
  entity_type TEXT,
  entity_id TEXT,
  outcome TEXT NOT NULL DEFAULT 'ok' CHECK (outcome IN ('ok', 'refused', 'error')),
  detail JSONB NOT NULL DEFAULT '{}'::jsonb,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS audit_logs_ws_created_idx ON vendre.audit_logs (workspace_id, created_at DESC);
CREATE INDEX IF NOT EXISTS audit_logs_ws_entity_idx ON vendre.audit_logs (workspace_id, entity_type, entity_id);
CREATE INDEX IF NOT EXISTS audit_logs_problems_idx ON vendre.audit_logs (created_at) WHERE outcome <> 'ok';

-- Cross-workspace duplicate warnings. VENDRE never merges, moves or copies a record between
-- workspaces: a row here only says "a record in another workspace looks like this one".
CREATE TABLE IF NOT EXISTS vendre.duplicate_warnings (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  entity_type TEXT NOT NULL CHECK (entity_type IN ('organization', 'contact')),
  entity_id BIGINT NOT NULL,
  other_workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  other_entity_id BIGINT NOT NULL,
  match_kind TEXT NOT NULL CHECK (match_kind IN ('email', 'phone', 'domain', 'name')),
  status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'dismissed', 'kept_separate')),
  resolved_by TEXT,
  resolved_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (other_workspace_id <> workspace_id),
  UNIQUE (workspace_id, entity_type, entity_id, other_workspace_id, other_entity_id, match_kind)
);
CREATE INDEX IF NOT EXISTS duplicate_warnings_ws_open_idx ON vendre.duplicate_warnings (workspace_id, entity_type, entity_id) WHERE status = 'open';

COMMIT;
