-- CRM audit: buyer lifecycle and company grouping, supplier categories, capacity, lead times and
-- structured certifications, and one inquiry reference format.
-- Additive only and safe to run more than once: no row is deleted and no existing value is changed,
-- except that a supplier's single category is copied into the new categories list.

-- Buyers: lifecycle stages (the old prospect / active / dormant values stay valid) and a job title so
-- each contact row says who the person is. company_key groups contacts of the same company.
ALTER TABLE buyers DROP CONSTRAINT IF EXISTS buyers_status_check;
ALTER TABLE buyers ADD CONSTRAINT buyers_status_check
  CHECK (status IN ('prospect', 'contacted', 'qualified', 'active', 'dormant', 'lost'));
ALTER TABLE buyers ADD COLUMN IF NOT EXISTS job_title TEXT;
ALTER TABLE buyers ADD COLUMN IF NOT EXISTS company_key TEXT GENERATED ALWAYS AS (lower(btrim(company_name))) STORED;
CREATE INDEX IF NOT EXISTS buyers_company_key_idx ON buyers (company_key);
CREATE INDEX IF NOT EXISTS buyers_email_idx ON buyers (lower(email));

-- Suppliers: several categories, capacity and lead time as entered by staff.
ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS categories TEXT[] NOT NULL DEFAULT '{}';
UPDATE suppliers SET categories = ARRAY[btrim(category)]
  WHERE categories = '{}' AND category IS NOT NULL AND btrim(category) <> '';
ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS capacity TEXT;
ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS lead_time_min_days INTEGER CHECK (lead_time_min_days BETWEEN 0 AND 365);
ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS lead_time_max_days INTEGER CHECK (lead_time_max_days BETWEEN 0 AND 365);
CREATE INDEX IF NOT EXISTS suppliers_categories_idx ON suppliers USING gin (categories);

-- Structured certifications. The old free-text suppliers.certifications list is kept as it is.
CREATE TABLE IF NOT EXISTS supplier_certifications (
  id BIGSERIAL PRIMARY KEY,
  supplier_id BIGINT NOT NULL REFERENCES suppliers(id),
  name TEXT NOT NULL CHECK (btrim(name) <> ''),
  certificate_number TEXT,
  issued_by TEXT,
  issued_on DATE,
  expires_on DATE NOT NULL,
  notes TEXT,
  created_by TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (issued_on IS NULL OR expires_on >= issued_on)
);
CREATE INDEX IF NOT EXISTS supplier_certifications_supplier_idx ON supplier_certifications (supplier_id);
CREATE INDEX IF NOT EXISTS supplier_certifications_expiry_idx ON supplier_certifications (expires_on);

-- Inquiry references: a row inserted without one gets CRM-00000 style, the same format as the
-- application (lib/references.ts). Existing references are not touched.
CREATE OR REPLACE FUNCTION inquiries_default_reference() RETURNS trigger LANGUAGE plpgsql AS $f$
BEGIN
  IF NEW.reference IS NULL OR btrim(NEW.reference) = '' THEN
    NEW.reference := 'CRM-' || lpad(NEW.id::text, 5, '0');
  END IF;
  RETURN NEW;
END
$f$;
DROP TRIGGER IF EXISTS inquiries_default_reference ON inquiries;
CREATE TRIGGER inquiries_default_reference BEFORE INSERT ON inquiries
  FOR EACH ROW EXECUTE FUNCTION inquiries_default_reference();
UPDATE inquiries SET reference = 'CRM-' || lpad(id::text, 5, '0') WHERE reference IS NULL OR btrim(reference) = '';
