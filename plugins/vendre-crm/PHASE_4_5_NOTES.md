# Phase 4.5: workspace scoping and migration parsing

## Issue A: workspace scoping in the data-access layer

- `BaseRepository::findById()` and `delete()` are unscoped and now refuse to run on a workspace-scoped table (`LogicException`). Only `UserRepository` (global `users` table, `$workspaceScoped = false`) uses them.
- `findInWorkspace($workspaceId, $id)` and `deleteInWorkspace($workspaceId, $id)` match `id` and `workspace_id` in SQL.
- `save()` refuses an existing id that belongs to another workspace (`CrossWorkspaceAccessException`), and `UPDATE` also matches `workspace_id`.
- `$workspaceReferences` checks that linked ids belong to the same workspace: contacts.organization_id; leads.organization_id, contact_id, converted_deal_id; deals.pipeline_stage_id, organization_id, contact_id, lead_id.
- Relationship lookups take the workspace first: `findByOrganization`, `findByStage`, `findByRelated`, `findByOwner`, `findByEntity`.
- All services use the scoped methods; roles and owner/admin permissions are unchanged (PermissionRepository / WpPermissionRepository).
- Not yet checked: polymorphic `related_type`/`related_id` on activities, notes, tasks and research records.

## Issue B: the two migration runners

| Runner | Used by | Database | Tracking table |
| --- | --- | --- | --- |
| `Persistence/Migrations/MigrationRunner` | standalone engine and tests | PDO `Database` | `vendre_migrations` |
| `WordPress/WpMigrationRunner` | plugin activation (`vendre-crm.php`) | `WpDatabase` over `$wpdb` | `{prefix}vendre_migrations` |

- The engine runner dropped every statement that started with `--`, so `20261102000001_create_workspaces.sql` was recorded without creating the table. The WordPress runner stripped comment lines and was not affected by that, but both split naively on `;` + newline.
- Both now use `SqlStatementSplitter`: line (`-- `, `#`) and block comments removed, MySQL `/*! */` kept, no split inside quotes or backticks, an unterminated quote or comment is an error, a file with no statement is an error.
- Failures name the version, file and statement number; ordering by version and "applied once" are unchanged.
