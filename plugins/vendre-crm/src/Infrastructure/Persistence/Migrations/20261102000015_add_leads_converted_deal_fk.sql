-- leads.converted_deal_id -> deals.id. Added here because deals is created after leads,
-- and MySQL refuses a foreign key to a table that does not exist yet.
ALTER TABLE `leads` ADD CONSTRAINT `leads_converted_deal_id_foreign` FOREIGN KEY (`converted_deal_id`) REFERENCES `deals` (`id`) ON DELETE SET NULL;
