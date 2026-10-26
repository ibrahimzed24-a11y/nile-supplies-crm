-- Buyer outreach emails sent with an attachment (app/api/outreach/send) are logged in
-- email_dispatches with kind 'buyer_outreach' and entity_type 'buyer'. Additive only: it widens
-- the two lists. Run after 010, which re-asserts the narrower kind list.
ALTER TABLE email_dispatches DROP CONSTRAINT IF EXISTS email_dispatches_kind_check;
ALTER TABLE email_dispatches ADD CONSTRAINT email_dispatches_kind_check
  CHECK (kind IN ('weekly_qc', 'post_delivery', 'supplier_rfq', 'supplier_quote_link', 'quote_pi', 'supplier_po', 'inbound_quote', 'buyer_outreach'));

ALTER TABLE email_dispatches DROP CONSTRAINT IF EXISTS email_dispatches_entity_type_check;
ALTER TABLE email_dispatches ADD CONSTRAINT email_dispatches_entity_type_check
  CHECK (entity_type IN ('inquiry', 'order', 'buyer'));
