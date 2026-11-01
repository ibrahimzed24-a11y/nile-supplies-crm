-- VENDRE-MW-02, part 1: workspaces, roles and workspace membership.
-- Everything VENDRE owns lives in its own schema, vendre, so no Nile Supplies table, row or
-- constraint in public is touched. Additive and safe to run more than once.
-- Not applied to any live database by this slice: CI applies it to a throwaway Postgres only.

BEGIN;

CREATE SCHEMA IF NOT EXISTS vendre;

-- The five roles. Permissions per role live in lib/vendre/roles.ts; rank orders them, and a
-- member may only grant roles below their own (a VENDRE Owner may grant any).
CREATE TABLE IF NOT EXISTS vendre.roles (
  key TEXT PRIMARY KEY CHECK (key ~ '^[a-z_]{3,40}$'),
  label TEXT NOT NULL UNIQUE,
  rank INTEGER NOT NULL UNIQUE CHECK (rank BETWEEN 1 AND 100)
);

INSERT INTO vendre.roles (key, label, rank) VALUES
  ('vendre_owner', 'VENDRE Owner', 100),
  ('workspace_admin', 'Workspace Administrator', 80),
  ('sales_manager', 'Sales Manager', 60),
  ('sales_rep', 'Sales Representative', 40),
  ('read_only', 'Read-only User', 10)
ON CONFLICT (key) DO NOTHING;

CREATE TABLE IF NOT EXISTS vendre.workspaces (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  slug TEXT NOT NULL UNIQUE CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$' AND length(slug) <= 40),
  name TEXT NOT NULL UNIQUE CHECK (length(btrim(name)) BETWEEN 1 AND 80),
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- The two workspaces. Agency Sales starts empty: no Agency data is imported here.
INSERT INTO vendre.workspaces (slug, name) VALUES
  ('vendre-sales', 'VENDRE Sales'),
  ('agency-sales', 'Agency Sales')
ON CONFLICT (slug) DO NOTHING;

-- One row per person per workspace. A person may belong to both workspaces, with a role in each.
-- Members are keyed by normalised email; tying them to a sign-in account is VENDRE-MW-03/04.
CREATE TABLE IF NOT EXISTS vendre.workspace_members (
  workspace_id UUID NOT NULL REFERENCES vendre.workspaces(id),
  email TEXT NOT NULL CHECK (email = lower(btrim(email)) AND email ~ '^[^@\s]+@[^@\s]+\.[^@\s]+$'),
  role_key TEXT NOT NULL REFERENCES vendre.roles(key),
  is_active BOOLEAN NOT NULL DEFAULT true,
  invited_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (workspace_id, email)
);

CREATE INDEX IF NOT EXISTS workspace_members_email_idx ON vendre.workspace_members (email) WHERE is_active;
CREATE INDEX IF NOT EXISTS workspace_members_role_idx ON vendre.workspace_members (workspace_id, role_key) WHERE is_active;

-- The first owner, in both workspaces (the owner's decision in the VENDRE thread).
INSERT INTO vendre.workspace_members (workspace_id, email, role_key, invited_by)
SELECT w.id, 'ibraxeid89@gmail.com', 'vendre_owner', 'migration:013'
FROM vendre.workspaces w
WHERE w.slug IN ('vendre-sales', 'agency-sales')
ON CONFLICT (workspace_id, email) DO NOTHING;

-- The caller's role in a workspace, or NULL when they are not an active member of an active
-- workspace. Not SECURITY DEFINER, with a fixed search_path; the RLS policies of MW-03 build on it.
CREATE OR REPLACE FUNCTION vendre.member_role(p_workspace UUID, p_email TEXT)
RETURNS TEXT
LANGUAGE sql
STABLE
SET search_path = vendre, pg_temp
AS $$
  SELECT m.role_key
  FROM vendre.workspace_members m
  JOIN vendre.workspaces w ON w.id = m.workspace_id
  WHERE m.workspace_id = p_workspace
    AND m.email = lower(btrim(p_email))
    AND m.is_active
    AND w.is_active
$$;

COMMIT;
