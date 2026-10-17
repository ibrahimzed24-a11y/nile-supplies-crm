-- Nile Supplies CRM: initial schema. Safe to run more than once.

-- Staff accounts. There is no self sign-up: an administrator inserts rows here.
CREATE TABLE IF NOT EXISTS crm_users (
  id BIGSERIAL PRIMARY KEY,
  email TEXT NOT NULL UNIQUE CHECK (email = lower(email) AND email ~ '^[^@\s]+@nilesupplies\.com$'),
  name TEXT,
  password_hash TEXT,
  role TEXT NOT NULL DEFAULT 'staff' CHECK (role IN ('admin', 'staff')),
  is_active BOOLEAN NOT NULL DEFAULT true,
  last_login_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS suppliers (
  id BIGSERIAL PRIMARY KEY,
  company_name TEXT NOT NULL,
  contact_name TEXT,
  email TEXT,
  phone TEXT,
  category TEXT,
  governorate TEXT,
  certifications TEXT[] NOT NULL DEFAULT '{}',
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'onboarding', 'paused')),
  notes TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS buyers (
  id BIGSERIAL PRIMARY KEY,
  company_name TEXT NOT NULL,
  contact_name TEXT,
  email TEXT,
  phone TEXT,
  property_type TEXT,
  atoll TEXT,
  country TEXT NOT NULL DEFAULT 'Maldives',
  status TEXT NOT NULL DEFAULT 'prospect' CHECK (status IN ('prospect', 'active', 'dormant')),
  notes TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS inquiries (
  id BIGSERIAL PRIMARY KEY,
  reference TEXT UNIQUE,
  buyer_id BIGINT REFERENCES buyers(id) ON DELETE SET NULL,
  category TEXT,
  details TEXT,
  status TEXT NOT NULL DEFAULT 'new' CHECK (status IN ('new', 'quoting', 'quoted', 'won', 'lost', 'closed')),
  sla_deadline TIMESTAMPTZ NOT NULL DEFAULT (now() + interval '48 hours'),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS orders (
  id BIGSERIAL PRIMARY KEY,
  reference TEXT UNIQUE,
  inquiry_id BIGINT REFERENCES inquiries(id) ON DELETE SET NULL,
  buyer_id BIGINT REFERENCES buyers(id) ON DELETE SET NULL,
  supplier_id BIGINT REFERENCES suppliers(id) ON DELETE SET NULL,
  shipment_stage TEXT NOT NULL DEFAULT 'PO Issued'
    CHECK (shipment_stage IN ('PO Issued', 'In Production', 'QC Passed', 'Shipped', 'Delivered')),
  value_usd NUMERIC(12, 2),
  eta DATE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS activities (
  id BIGSERIAL PRIMARY KEY,
  entity_type TEXT NOT NULL CHECK (entity_type IN ('supplier', 'buyer', 'inquiry', 'order')),
  entity_id BIGINT NOT NULL,
  note TEXT NOT NULL,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS inquiries_status_sla_idx ON inquiries (status, sla_deadline);
CREATE INDEX IF NOT EXISTS orders_stage_idx ON orders (shipment_stage);
CREATE INDEX IF NOT EXISTS activities_entity_idx ON activities (entity_type, entity_id);
