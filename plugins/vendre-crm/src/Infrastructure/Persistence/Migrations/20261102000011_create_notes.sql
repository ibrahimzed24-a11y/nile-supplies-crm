-- Notes attached to related records.
CREATE TABLE IF NOT EXISTS `notes` (
  `id` char(36) NOT NULL,
  `workspace_id` char(36) NOT NULL,
  `related_type` varchar(50) NOT NULL,
  `related_id` char(36) NOT NULL,
  `content` text NOT NULL,
  `owner_id` char(36) DEFAULT NULL,
  `created_by` char(36) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `notes_workspace_id_index` (`workspace_id`),
  KEY `notes_related_index` (`related_type`, `related_id`),
  KEY `notes_owner_id_index` (`owner_id`),
  CONSTRAINT `notes_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces` (`id`) ON DELETE CASCADE,
  CONSTRAINT `notes_owner_id_foreign` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `notes_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
