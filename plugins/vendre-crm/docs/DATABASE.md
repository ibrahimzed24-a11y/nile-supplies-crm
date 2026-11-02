# VENDRE CRM - Database Schema

Normalized, maintainable MySQL-compatible schema. Versioned migrations live in
`src/Infrastructure/Persistence/Migrations/` and are run by `MigrationRunner`.

## Tables

| Table | Purpose |
|---|---|
| `workspaces` | Top-level data isolation boundary. Two default workspaces seeded: VENDRE Sales, Agency Sales. |
| `users` | Standalone authentication (dev only). Replaced by WP users on port. |
| `workspace_members` | Links users to workspaces with roles (admin, manager, sales, view_only). |
| `organizations` | Company records owned by a workspace. |
| `contacts` | Individual people; multiple per organization; owned by a workspace. |
| `leads` | Prospects; statuses new/researching/contacted/qualified/unqualified/converted. History preserved after conversion via `converted_deal_id`. |
| `deals` | Sales opportunities in the pipeline. |
| `pipeline_stages` | Configurable pipeline stages per workspace (default 8 stages seedable). |
| `activities` | Calls, meetings, follow-ups, emails, notes, other interactions. |
| `tasks` | Tasks/follow-ups with due dates, priority, status, completion. |
| `notes` | Free-form notes attached to any related record. |
| `research_records` | Research sources, evidence, verification status. Never auto-generated. |
| `duplicate_matches` | Possible duplicates for manual review (no auto-merge). |
| `audit_logs` | Who changed what, when, in which workspace. |
| `vendre_migrations` | Migration tracking table. |

## Key relationships

- `organizations.workspace_id` -> `workspaces.id` (CASCADE)
- `contacts.workspace_id` -> `workspaces.id` (CASCADE); `contacts.organization_id` -> `organizations.id` (SET NULL)
- `leads.workspace_id` -> `workspaces.id` (CASCADE); `leads.converted_deal_id` -> `deals.id` (SET NULL)
- `deals.workspace_id` -> `workspaces.id` (CASCADE); `deals.pipeline_stage_id` -> `pipeline_stages.id` (RESTRICT)
- `tasks`, `activities`, `notes`, `research_records`, `duplicate_matches`, `audit_logs` all have `workspace_id` -> `workspaces.id` (CASCADE)

## Indexes

Every table has indexes on `workspace_id` plus query-relevant columns
(e.g., `organizations(name)`, `contacts(email)`, `leads(qualification_status)`,
`deals(value)`, `tasks(due_date)`, `audit_logs(created_at)`).

## Deletion policies

- Workspace deletion cascades to all its records (strong isolation).
- User deletion sets `SET NULL` on ownership fields (records retained, audit preserved).
- Pipeline stage deletion is `RESTRICT` while deals reference it.

## Portability to WordPress

- `char(36)` UUID IDs map to `bigint` WP-style IDs via Katteb's `$wpdb` adapter.
- Table names can be prefixed with `wp_` or `vendre_`.
- JSON columns (`tags`, `evidence_references`, `old_values`, `new_values`) are MySQL 5.7+; Katteb may serialize to PHP strings for older MySQL.

## Running migrations

```php
$runner = new \Vendre\Crm\Infrastructure\Persistence\Migrations\MigrationRunner($db, $migrationsDir);
$ran = $runner->run(); // returns list of versions applied
```

Migrations are idempotent (tracked in `vendre_migrations`).
