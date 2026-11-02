# VENDRE CRM on WordPress: port decisions

## Decisions taken
- **IDs stay char(36)** (UUID strings). WP user IDs are stored as their decimal string in `users.id` and `workspace_members.user_id`. No schema change.
- **Tables are prefixed** `{$wpdb->prefix}vendre_*`; migrations are tracked in `{$wpdb->prefix}vendre_migrations`.
- **WpDatabase** extends the engine `Database` so repositories work unchanged; every value is escaped with `$wpdb->prepare()`. No PDO.
- **No passwords in the CRM.** `WpAuthRepository` uses `wp_get_current_user`, `get_user_by` and `wp_authenticate`. createUser / updateUser / deleteUser are refused: users are managed in WordPress. `syncMirror()` keeps a `users` row (empty password_hash) for the foreign keys.
- **Roles → capabilities** (`Roles.php`): Owner, Admin, Manager, Sales, View-only become `vendre_owner` … `vendre_view_only`. Access needs BOTH the role in that workspace to allow the action AND the WP capability. The WP administrator gets the owner capabilities but still needs a workspace membership to see data.
- **Workspace isolation**: the active workspace lives in user meta and is re-checked against `workspace_members` on every read; request input is only accepted after a membership check.
- **CSRF** uses WP nonces (`WpCsrf`, `wp_nonce_field`, `check_admin_referer`).
- **Deactivation and uninstall delete nothing.**
- **`src/Application/Services` is untouched.**

## Decision required from the owner: CASCADE delete
`workspace_members` and every CRM table reference `workspaces` (and `users`) with ON DELETE CASCADE. Deleting a workspace deletes all its CRM data. `WpDatabase` refuses `DELETE FROM vendre_workspaces / vendre_users`, `TRUNCATE` and `DROP TABLE` unless `confirmCascadeDelete(true)` is called after an explicit admin confirmation. Choose: (a) keep CASCADE behind a typed confirmation screen, (b) switch to soft delete (is_active = 0) only, or (c) RESTRICT foreign keys.

## Engine defect found
The engine `MigrationRunner` skips a statement that starts with a `--` comment, so e.g. `20261102000001` never creates its table. `WpMigrationRunner` strips comment lines first. The engine runner was not changed.

## Not done yet
- Wiring the engine controllers and views into WP admin pages (only the workspace switcher exists).
- Enqueueing `public/assets` through `wp_enqueue_*`.
- Seeding the first Owner membership (who owns VENDRE Sales and Agency Sales).
- A test on a staging WordPress with the real theme. Nothing was installed on the live site.
