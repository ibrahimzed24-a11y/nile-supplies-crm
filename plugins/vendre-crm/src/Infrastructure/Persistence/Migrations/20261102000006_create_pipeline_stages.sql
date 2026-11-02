-- Pipeline stages: configurable per workspace.
CREATE TABLE IF NOT EXISTS `pipeline_stages` (
  `id` char(36) NOT NULL,
  `workspace_id` char(36) NOT NULL,
  `name` varchar(100) NOT NULL,
  `slug` varchar(100) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `color` varchar(20) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_closed_won` tinyint(1) NOT NULL DEFAULT 0,
  `is_closed_lost` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `pipeline_stages_workspace_id_index` (`workspace_id`),
  KEY `pipeline_stages_workspace_sort_index` (`workspace_id`, `sort_order`),
  UNIQUE KEY `pipeline_stages_workspace_slug_unique` (`workspace_id`, `slug`),
  CONSTRAINT `pipeline_stages_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
