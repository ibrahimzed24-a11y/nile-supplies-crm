-- SQLite-compatible test schema for VENDRE CRM integration tests.
-- Mirrors src/Infrastructure/Persistence/Migrations/*.sql (MySQL canonical).
-- Used only by the isolated integration test suite.

PRAGMA foreign_keys = ON;

DROP TABLE IF EXISTS `vendre_migrations`;
DROP TABLE IF EXISTS `audit_logs`;
DROP TABLE IF EXISTS `duplicate_matches`;
DROP TABLE IF EXISTS `research_records`;
DROP TABLE IF EXISTS `notes`;
DROP TABLE IF EXISTS `tasks`;
DROP TABLE IF EXISTS `activities`;
DROP TABLE IF EXISTS `deals`;
DROP TABLE IF EXISTS `leads`;
DROP TABLE IF EXISTS `pipeline_stages`;
DROP TABLE IF EXISTS `contacts`;
DROP TABLE IF EXISTS `organizations`;
DROP TABLE IF EXISTS `workspace_members`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `workspaces`;

CREATE TABLE `workspaces` (
  `id` TEXT PRIMARY KEY,
  `name` TEXT NOT NULL,
  `slug` TEXT NOT NULL UNIQUE,
  `code` TEXT NOT NULL UNIQUE,
  `is_active` INTEGER NOT NULL DEFAULT 1,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT
);

CREATE TABLE `users` (
  `id` TEXT PRIMARY KEY,
  `email` TEXT NOT NULL UNIQUE,
  `password_hash` TEXT NOT NULL,
  `name` TEXT NOT NULL,
  `role` TEXT NOT NULL DEFAULT 'sales',
  `is_active` INTEGER NOT NULL DEFAULT 1,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT
);

CREATE TABLE `workspace_members` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `user_id` TEXT NOT NULL,
  `role` TEXT NOT NULL DEFAULT 'sales',
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (`workspace_id`, `user_id`),
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
);

CREATE TABLE `organizations` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `name` TEXT NOT NULL,
  `website` TEXT,
  `industry` TEXT,
  `country` TEXT,
  `city` TEXT,
  `address` TEXT,
  `business_email` TEXT,
  `phone` TEXT,
  `company_size` TEXT,
  `lead_source` TEXT,
  `notes` TEXT,
  `tags` TEXT,
  `created_by` TEXT,
  `updated_by` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`updated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `contacts` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `organization_id` TEXT,
  `first_name` TEXT NOT NULL,
  `last_name` TEXT NOT NULL,
  `job_title` TEXT,
  `email` TEXT,
  `phone` TEXT,
  `whatsapp` TEXT,
  `country` TEXT,
  `linkedin_url` TEXT,
  `notes` TEXT,
  `tags` TEXT,
  `owner_id` TEXT,
  `created_by` TEXT,
  `updated_by` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`organization_id`) REFERENCES `organizations`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`owner_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`updated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `pipeline_stages` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `name` TEXT NOT NULL,
  `slug` TEXT NOT NULL,
  `sort_order` INTEGER NOT NULL DEFAULT 0,
  `color` TEXT,
  `is_default` INTEGER NOT NULL DEFAULT 0,
  `is_closed_won` INTEGER NOT NULL DEFAULT 0,
  `is_closed_lost` INTEGER NOT NULL DEFAULT 0,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT,
  UNIQUE (`workspace_id`, `slug`),
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE
);

CREATE TABLE `leads` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `organization_id` TEXT,
  `contact_id` TEXT,
  `name` TEXT NOT NULL,
  `industry` TEXT,
  `country` TEXT,
  `website` TEXT,
  `email` TEXT,
  `phone` TEXT,
  `lead_source` TEXT,
  `qualification_status` TEXT NOT NULL DEFAULT 'new',
  `lead_priority` TEXT,
  `lead_score` INTEGER,
  `research_notes` TEXT,
  `verification_status` TEXT NOT NULL DEFAULT 'unverified',
  `evidence_references` TEXT,
  `next_action` TEXT,
  `owner_id` TEXT,
  `converted_deal_id` TEXT,
  `created_by` TEXT,
  `updated_by` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`organization_id`) REFERENCES `organizations`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`contact_id`) REFERENCES `contacts`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`owner_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`converted_deal_id`) REFERENCES `deals`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`updated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `deals` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `pipeline_stage_id` TEXT NOT NULL,
  `organization_id` TEXT,
  `contact_id` TEXT,
  `lead_id` TEXT,
  `name` TEXT NOT NULL,
  `value` REAL NOT NULL DEFAULT 0,
  `currency` TEXT NOT NULL DEFAULT 'USD',
  `expected_close_date` TEXT,
  `probability` INTEGER NOT NULL DEFAULT 0,
  `lost_reason` TEXT,
  `next_follow_up` TEXT,
  `notes` TEXT,
  `owner_id` TEXT,
  `created_by` TEXT,
  `updated_by` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`pipeline_stage_id`) REFERENCES `pipeline_stages`(`id`),
  FOREIGN KEY (`organization_id`) REFERENCES `organizations`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`contact_id`) REFERENCES `contacts`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`lead_id`) REFERENCES `leads`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`owner_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`updated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `activities` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `activity_type` TEXT NOT NULL,
  `related_type` TEXT NOT NULL,
  `related_id` TEXT NOT NULL,
  `date_time` TEXT NOT NULL,
  `outcome` TEXT,
  `notes` TEXT,
  `owner_id` TEXT,
  `created_by` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`owner_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `tasks` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `title` TEXT NOT NULL,
  `description` TEXT,
  `due_date` TEXT,
  `priority` TEXT NOT NULL DEFAULT 'medium',
  `status` TEXT NOT NULL DEFAULT 'pending',
  `related_type` TEXT NOT NULL,
  `related_id` TEXT NOT NULL,
  `owner_id` TEXT,
  `completed_at` TEXT,
  `created_by` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`owner_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `notes` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `related_type` TEXT NOT NULL,
  `related_id` TEXT NOT NULL,
  `content` TEXT NOT NULL,
  `owner_id` TEXT,
  `created_by` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`owner_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `research_records` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `related_type` TEXT NOT NULL,
  `related_id` TEXT NOT NULL,
  `source` TEXT NOT NULL,
  `reference_url` TEXT,
  `date_researched` TEXT,
  `evidence` TEXT,
  `verification_status` TEXT NOT NULL DEFAULT 'researched',
  `confidence_level` INTEGER,
  `reviewer_id` TEXT,
  `next_verification_date` TEXT,
  `created_by` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TEXT,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`reviewer_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `duplicate_matches` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `entity_type` TEXT NOT NULL,
  `entity_id` TEXT NOT NULL,
  `matched_type` TEXT NOT NULL,
  `matched_id` TEXT NOT NULL,
  `match_field` TEXT NOT NULL,
  `match_value` TEXT NOT NULL,
  `status` TEXT NOT NULL DEFAULT 'pending',
  `reviewed_by` TEXT,
  `reviewed_at` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `audit_logs` (
  `id` TEXT PRIMARY KEY,
  `workspace_id` TEXT NOT NULL,
  `user_id` TEXT,
  `action` TEXT NOT NULL,
  `entity_type` TEXT NOT NULL,
  `entity_id` TEXT NOT NULL,
  `old_values` TEXT,
  `new_values` TEXT,
  `ip_address` TEXT,
  `created_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`workspace_id`) REFERENCES `workspaces`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
);

CREATE TABLE `vendre_migrations` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `version` TEXT NOT NULL UNIQUE,
  `migration` TEXT NOT NULL,
  `batch` INTEGER NOT NULL DEFAULT 1,
  `migrated_at` TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
