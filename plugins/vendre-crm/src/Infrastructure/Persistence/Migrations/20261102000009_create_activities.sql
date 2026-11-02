-- Activities: calls, meetings, follow-ups, emails, notes, other interactions.
CREATE TABLE IF NOT EXISTS `activities` (
  `id` char(36) NOT NULL,
  `workspace_id` char(36) NOT NULL,
  `activity_type` varchar(50) NOT NULL,
  `related_type` varchar(50) NOT NULL,
  `related_id` char(36) NOT NULL,
  `date_time` datetime NOT NULL,
  `outcome` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `owner_id` char(36) DEFAULT NULL,
  `created_by` char(36) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `activities_workspace_id_index` (`workspace_id`),
  KEY `activities_related_index` (`related_type`, `related_id`),
  KEY `activities_workspace_date_index` (`workspace_id`, `date_time`),
  KEY `activities_owner_id_index` (`owner_id`),
  KEY `activities_type_index` (`activity_type`),
  CONSTRAINT `activities_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces` (`id`) ON DELETE CASCADE,
  CONSTRAINT `activities_owner_id_foreign` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `activities_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
