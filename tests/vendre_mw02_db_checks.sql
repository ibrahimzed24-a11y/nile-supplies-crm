-- VENDRE-MW-02 database checks. Run by .github/workflows/vendre-db.yml against a throwaway CI
-- Postgres after every migration has been applied. The probe rows exist only inside this
-- transaction, which is rolled back; nothing here ever runs against a live database.
\set ON_ERROR_STOP on
BEGIN;
DO $$
DECLARE
  ws_a UUID;
  ws_b UUID;
  org_a BIGINT;
  n INTEGER;
BEGIN
  SELECT count(*) INTO n FROM vendre.workspaces WHERE (slug, name) IN (('vendre-sales', 'VENDRE Sales'), ('agency-sales', 'Agency Sales'));
  IF n <> 2 THEN RAISE EXCEPTION 'expected the 2 workspaces, found %', n; END IF;

  SELECT count(*) INTO n FROM vendre.roles WHERE label IN ('VENDRE Owner', 'Workspace Administrator', 'Sales Manager', 'Sales Representative', 'Read-only User');
  IF n <> 5 THEN RAISE EXCEPTION 'expected the 5 roles, found %', n; END IF;

  SELECT count(*) INTO n FROM vendre.workspace_members WHERE email = 'ibraxeid89@gmail.com' AND role_key = 'vendre_owner' AND is_active;
  IF n <> 2 THEN RAISE EXCEPTION 'owner should be in both workspaces, found %', n; END IF;

  SELECT count(*) INTO n FROM information_schema.columns
  WHERE table_schema = 'vendre' AND column_name = 'workspace_id' AND is_nullable = 'NO'
    AND table_name IN ('organizations', 'contacts', 'deals', 'activities', 'tasks', 'campaigns', 'evidence', 'agent_runs');
  IF n <> 8 THEN RAISE EXCEPTION 'workspace_id NOT NULL on 8 record tables, found %', n; END IF;
  PERFORM 1 FROM information_schema.columns WHERE table_schema = 'vendre' AND table_name = 'audit_logs' AND column_name = 'workspace_id';
  IF NOT FOUND THEN RAISE EXCEPTION 'audit_logs has no workspace_id'; END IF;

  SELECT count(*) INTO n FROM vendre.contacts;
  IF n <> 0 THEN RAISE EXCEPTION 'migrations must not create records, found % contacts', n; END IF;

  SELECT id INTO ws_a FROM vendre.workspaces WHERE slug = 'vendre-sales';
  SELECT id INTO ws_b FROM vendre.workspaces WHERE slug = 'agency-sales';

  IF vendre.member_role(ws_a, ' IbraXeid89@Gmail.com ') IS DISTINCT FROM 'vendre_owner' THEN RAISE EXCEPTION 'member_role did not find the owner'; END IF;
  IF vendre.member_role(ws_a, 'nobody@example.com') IS NOT NULL THEN RAISE EXCEPTION 'member_role returned a role for a non-member'; END IF;

  INSERT INTO vendre.organizations (workspace_id, name, domain) VALUES (ws_a, '  CI   Probe Org ', 'example.com') RETURNING id INTO org_a;
  PERFORM 1 FROM vendre.organizations WHERE id = org_a AND name_key = 'ci probe org';
  IF NOT FOUND THEN RAISE EXCEPTION 'name_key not normalised'; END IF;

  BEGIN
    INSERT INTO vendre.contacts (workspace_id, organization_id, full_name) VALUES (ws_b, org_a, 'CI Probe');
    RAISE EXCEPTION 'a contact in Agency Sales was linked to a VENDRE Sales organization';
  EXCEPTION WHEN foreign_key_violation THEN NULL;
  END;

  INSERT INTO vendre.contacts (workspace_id, organization_id, full_name, email, phone) VALUES (ws_a, org_a, 'CI Probe', 'Probe@Example.com', '+20 100 000 0000');
  BEGIN
    INSERT INTO vendre.contacts (workspace_id, full_name, email) VALUES (ws_a, 'CI Probe 2', ' probe@example.com');
    RAISE EXCEPTION 'a duplicate email was accepted inside one workspace';
  EXCEPTION WHEN unique_violation THEN NULL;
  END;
  INSERT INTO vendre.contacts (workspace_id, full_name, email) VALUES (ws_b, 'CI Probe', 'probe@example.com');

  SELECT count(*) INTO n FROM vendre.contacts WHERE email_key = 'probe@example.com';
  IF n <> 2 THEN RAISE EXCEPTION 'same email in two workspaces should be 2 separate rows, found %', n; END IF;

  BEGIN
    INSERT INTO vendre.evidence (workspace_id, kind, title, storage_key) VALUES (ws_a, 'file', 'probe', ws_b::text || '/probe.pdf');
    RAISE EXCEPTION 'evidence accepted a storage key under another workspace';
  EXCEPTION WHEN check_violation THEN NULL;
  END;

  BEGIN
    INSERT INTO vendre.duplicate_warnings (workspace_id, entity_type, entity_id, other_workspace_id, other_entity_id, match_kind) VALUES (ws_a, 'contact', 1, ws_a, 2, 'email');
    RAISE EXCEPTION 'a warning pointing at its own workspace was accepted';
  EXCEPTION WHEN check_violation THEN NULL;
  END;

  BEGIN
    INSERT INTO vendre.workspace_members (workspace_id, email, role_key) VALUES (ws_a, 'probe@example.com', 'admin');
    RAISE EXCEPTION 'an unknown role was accepted';
  EXCEPTION WHEN foreign_key_violation THEN NULL;
  END;

  RAISE NOTICE 'VENDRE-MW-02 database checks passed';
END $$;
ROLLBACK;
