-- Agent/introducer model (fixed fee or commission), alongside the existing margin flow. Additive and safe to re-run.
-- The same columns are also created lazily by app/api/inquiries/route.ts.
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS source TEXT;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS fee_model TEXT;
ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS intake JSONB;
