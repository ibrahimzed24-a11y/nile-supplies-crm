-- Duplicate matches: possible duplicates for manual review (no auto-merge).
CREATE TABLE IF NOT EXISTS `duplicate_matches` (
  `id` char(36) NOT NULL,
  `workspace_id` char(36) NOT NULL,
  `entity_type` varchar(50) NOT NULL,
  `entity_id` char(36) NOT NULL,
  `matched_type` varchar(50) NOT NULL,
  `matched_id` char(36) NOT NULL,
  `match_field` varchar(50) NOT NULL,
  `match_value` varchar(255) NOT NULL,
  `status` varchar(50) NOT NULL DEFAULT 'pending',
  `reviewed_by` char(36) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `duplicate_matches_workspace_id_index` (`workspace_id`),
  KEY `duplicate_matches_entity_index` (`entity_type`, `entity_id`),
  KEY `duplicate_matches_status_index` (`status`),
  KEY `duplicate_matches_match_field_index` (`match_field`),
  CONSTRAINT `duplicate_matches_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces` (`id`) ON DELETE CASCADE,
  CONSTRAINT `duplicate_matches_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
