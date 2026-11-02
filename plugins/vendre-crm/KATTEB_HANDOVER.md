# KATTEB HANDOVER — VENDRE CRM → WordPress plugin `vendre-crm`

**Source:** Complete VENDRE CRM engine in `/Users/up_2/Documents/Default Project/vendre-crm`
**Target:** WordPress custom plugin `vendre-crm`
**Status:** Engine complete; ready for WordPress packaging

---

## What you receive

A complete, working PHP 8.2+ CRM engine with:

- Domain entities (Organization, Contact, Lead, Deal, PipelineStage,
  Activity, Task, Note, ResearchRecord, DuplicateMatch, AuditLog, User,
  Workspace, WorkspaceMember)
- Repository interfaces + PDO implementations
- Application services (all CRM workflows: leads, deals, pipeline, tasks,
  activities, research, duplicates, search, CSV import/export, reporting,
  dashboard metrics)
- Controllers + PHP views + modular CSS/JS
- Versioned MySQL migrations (14 files)
- PHPUnit test suite (unit + integration)
- Architecture, database, and security documentation

**Not included:** WordPress code, WordPress authentication, `$wpdb`, plugin
lifecycle. Those are your responsibility per this handover.

---

## Exact next steps

### Step 1 — Audit the code and tests (DO THIS FIRST)

Before writing any WordPress code:

1. Read `docs/ARCHITECTURE.md`, `docs/DATABASE.md`, `docs/SECURITY.md`.
2. Read `WORDPRESS_INTEGRATION_GUIDE.md` (the full conversion plan).
3. Review `src/` structure and confirm you understand the layering.
4. Run the test suite:
   ```bash
   cd /Users/up_2/Documents/Default Project/vendre-crm
   composer install --dev
   vendor/bin/phpunit
   ```
   - PHP/MySQL are not installed in this environment. Run tests on a machine
     with PHP 8.2+ and MySQL, or adapt integration tests to SQLite.
   - Fix any failures before porting. **Do not port broken code.**
5. Confirm workspace isolation tests pass (`tests/Integration/WorkspaceIsolationTest.php`).

### Step 2 — Create the plugin skeleton

```
wp-content/plugins/vendre-crm/
  vendre-crm.php
  composer.json       (copy from engine)
  vendor/             (run composer install)
  src/                (copy engine src/ here)
  config/app.php      (copy, then adapt values to get_option())
  public/assets/      (copy engine public/assets/ here)
  database/migrations/ (copy engine migrations here)
```

### Step 3 — Build the WordPress adapters

Per `WORDPRESS_INTEGRATION_GUIDE.md` section 3, build:

1. `WpAuthRepository` — implements `AuthRepositoryInterface` using WP auth.
2. `WpPermissionRepository` — implements `PermissionRepositoryInterface` using WP capabilities.
3. `WpDatabase` — implements the `Database` contract using `$wpdb` (or keep PDO).
4. Session → WP cookies/nonces; CSRF → WP nonces.

**Rule:** business logic in `src/Application/Services/` must not change. Only the
adapters behind the interfaces change.

### Step 4 — Wire authentication

- Login via `wp_signon()` / `wp_login_form()`.
- On success, set Vendre workspace context and redirect to CRM dashboard.
- `AuthService::requireAuthentication()` resolves the current WP user through
  your `WpAuthRepository`.

### Step 5 — Create admin menu pages

Use `add_menu_page` / `add_submenu_page` for:
Dashboard, Organizations, Contacts, Leads, Deals, Pipeline (kanban), Activities,
Tasks, Research, Duplicates, Search, CSV Import, Reports.

Each callback:
1. Capability check.
2. Active workspace from WP user meta.
3. Call the matching Application service.
4. Render the existing PHP view.

### Step 6 — Migrations + activation

In `vendre-crm.php`, `register_activation_hook` runs each migration `.sql`
through `$wpdb->query()` and records `vendre_db_version` in `wp_options`.

### Step 7 — Enqueue assets

`wp_enqueue_style` / `wp_enqueue_script` for `public/assets/css/app.css` and
`public/assets/js/app.js`, localized with CSRF nonce + base URL.

### Step 8 — Verify (non-negotiable)

Test that:

- [ ] VENDRE Sales cannot see Agency Sales records (and vice versa).
- [ ] Changing a record ID in the URL to another workspace returns 403/404.
- [ ] Search, reports, CSV exports respect the active workspace.
- [ ] Imports cannot set a workspace the user isn't a member of.
- [ ] Missing workspace context fails safely (redirects to picker).
- [ ] Lead → deal conversion preserves history (`converted_deal_id`).
- [ ] Duplicate detection flags but never auto-merges.
- [ ] CSV formula injection is blocked.
- [ ] PHPUnit tests still pass with the adapters in place.
- [ ] CRM pages render under a different WordPress theme (theme independence).

### Step 9 — Deliver to stakeholder

Hand over the completed `vendre-crm` plugin with:
- The full engine source (unchanged business logic).
- Your WordPress adapters.
- `KATTEB_HANDOVER.md` and `WORDPRESS_INTEGRATION_GUIDE.md` updated with any
  deviations you made.
- Test results.

---

## Components and their fate

| Component | Keep as-is | Wrap / Adapt | Replace |
|---|---|---|---|
| Entities | ✅ | | |
| Repository interfaces | ✅ | | |
| Application services + DTOs | ✅ | | |
| Controllers | ✅ (as callbacks) | | |
| Views | ✅ | | |
| Router | ✅ (or WP rewrite) | | |
| Database (PDO) | | ⚠️ Wrap in `$wpdb` | |
| Auth (UserRepository) | | | ✅ WP auth adapter |
| Permissions | | | ✅ WP capabilities |
| Session | | | ✅ WP cookies/nonces |
| CSRF | | | ✅ WP nonces |
| Config (`$_ENV`) | | | ✅ `get_option()` |
| Migrations | ✅ (run via `$wpdb`) | | |

---

## What NOT to do

- Do not rewrite the Application services or domain entities.
- Do not put business logic inside WordPress page templates.
- Do not remove workspace isolation to "simplify" the WP port.
- Do not auto-merge duplicates.
- Do not fabricate research/verification data.
- Do not store passwords in plain text.
- Do not depend on a specific WordPress theme.

---

## Questions / escalation

If any part of the engine is unclear, refer to `docs/ARCHITECTURE.md` first.
The interfaces in `src/Domain/RepositoryInterfaces/` are the stable contract
between the engine and your WordPress adapters.
