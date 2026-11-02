# Phase 5 — WordPress admin screens (batch 1)

## What is in this batch
- `src/Presentation/Admin/AdminGuard.php`: one gate for every screen and form.
  - The workspace comes from the user's session (`WpSession::workspaceId()`), never from the request; a posted `workspace_id` is ignored.
  - It must be a workspace the user is a member of, and active.
  - The VENDRE role must allow the action (`Roles::allows`) and the WP user must hold the capability (`WpPermissionRepository::can`).
  - Every POST needs a nonce made for that exact form action (`wp_verify_nonce`); a delete nonce cannot create.
- `src/Presentation/Admin/Html.php`: output escaping (same as esc_html/esc_attr); only http(s) URLs become links.
- `src/Presentation/Admin/OrganizationsPage.php`: list, search, pagination, create, delete for the active workspace.
  - Forms are shown only to roles that may use them.
  - Fields are length-limited; the website must be http(s).
  - Notices come from a fixed list, so nothing from the URL is echoed.
  - A delete blocked by RESTRICT shows "blocked".
- `vendre-crm.php`:
  - Adds the "Organizations" submenu (cap `vendre_read`) and the `admin_post_vendre_org` handler.
  - The handler checks the capability, then the user, then the nonce, workspace and role, and redirects with `wp_safe_redirect`.
  - Request values are read as plain strings only (arrays are dropped), with `sanitize_text_field(wp_unslash())`.

## Tests
- `tests/Unit/Admin/AdminGuardTest.php` (11 tests): no workspace, non-member, forged id, inactive workspace, role without the action, sales cannot delete, nonce missing/array/wrong, nonce bound to the action.
- `tests/Integration/OrganizationsAdminPageTest.php` (15 tests, SQLite):
  - Rendering: XSS escaping, cross-workspace rows hidden, view_only sees no forms, notices whitelisted.
  - Form security: forged nonce creates nothing, a delete nonce cannot create, a posted workspace_id is ignored.
  - Permissions: view_only cannot create, sales cannot delete, another workspace's id returns not_found and the row stays.
  - Validation: invalid input is rejected, and unknown operations are denied.

## Not yet done (next batches)
Screens for Contacts, Leads, Deals, Pipeline, Activities, Tasks, Research, Duplicates, Search, CSV import and Reports, each built on AdminGuard in the same pattern. Translation wrappers (`__()`) for the screen strings.
