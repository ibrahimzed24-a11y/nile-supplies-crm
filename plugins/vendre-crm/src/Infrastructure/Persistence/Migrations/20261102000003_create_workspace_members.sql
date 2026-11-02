-- Workspace members: links users to workspaces with roles.
CREATE TABLE IF NOT EXISTS `workspace_members` (
  `id` char(36) NOT NULL,
  `workspace_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `role` varchar(50) NOT NULL DEFAULT 'sales',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `workspace_members_workspace_user_unique` (`workspace_id`, `user_id`),
  KEY `workspace_members_workspace_id_index` (`workspace_id`),
  KEY `workspace_members_user_id_index` (`user_id`),
  CONSTRAINT `workspace_members_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `workspaces` (`id`) ON DELETE CASCADE,
  CONSTRAINT `workspace_members_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
