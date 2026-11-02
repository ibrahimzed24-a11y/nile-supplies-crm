# WordPress Integration Guide

**Target plugin:** `vendre-crm` (custom WordPress plugin)

**Audience:** Katteb - the implementation agent who will integrate the finished
VENDRE CRM engine into WordPress.

This guide explains how to package the CRM engine into a WordPress custom
plugin, which components are reusable directly, which need WordPress adapters,
and how to preserve all business rules and workspace isolation.

> ⚠️ Do not upload raw PHP files and ask to "drop them into WordPress".
> Follow this guide, run the code audit + tests, then convert.

---

## 1. Plugin structure

Create a WordPress plugin directory:

```
wp-content/plugins/vendre-crm/
  vendre-crm.php              # Main plugin file (activation hook, bootstrap)
  vendor/                     # Composer autoload + PHPUnit (dev)
  src/                        # Copied from this CRM engine (unchanged business logic)
    Domain/, Application/, Infrastructure/, Presentation/, Routing/
  config/app.php              # Centralized config (adapt values to WP options)
  public/assets/              # CSS, JS (enqueued via WP)
  database/migrations/        # SQL migration files (copied)
  WORDPRESS_INTEGRATION_GUIDE.md
  KATTEB_HANDOVER.md
```

**Recommendation:** Copy the whole `vendre-crm/` engine folder into
`wp-content/plugins/vendre-crm/src/` (or keep `src/` at plugin root) and run
`composer install` inside the plugin to regenerate `vendor/autoload.php`.

---

## 2. Components reusable directly (no changes)

These can be copied into the plugin as-is:

| Component | Location | Notes |
|---|---|---|
| Domain entities | `src/Domain/Entities/` | Pure PHP, no WP dependency |
| Repository interfaces | `src/Domain/RepositoryInterfaces/` | Contracts stay identical |
| Application services + DTOs | `src/Application/` | Business logic; call from WP admin callbacks |
| Controllers | `src/Presentation/Controllers/` | Thin HTTP layer; reusable as page callbacks |
| Views (PHP templates) | `src/Presentation/Views/` | Reusable; theme-independent HTML |
| Router | `src/Routing/Router.php` | Reusable or replace with WP rewrite rules |
| Database class | `src/Infrastructure/Persistence/Database.php` | Reusable if keeping PDO; or wrap in WP adapter |
| Migrations | `src/Infrastructure/Persistence/Migrations/*.sql` | Run via `$wpdb` on activation |
| CSS + JS | `public/assets/` | Enqueue via `wp_enqueue_style`/`wp_enqueue_script` |

---

## 3. Components needing WordPress adapters

Build these adapters against the existing interfaces so business logic does
not change.

| Standalone component | Interface | WordPress adapter to build |
|---|---|---|
| Authentication | `AuthRepositoryInterface` (`src/Domain/RepositoryInterfaces/AuthRepositoryInterface.php`) | `WpAuthRepository`: `wp_authenticate($email, $password)`, `wp_get_current_user()`, map WP user ID -> Vendre `User` entity |
| Authorization | `PermissionRepositoryInterface` | `WpPermissionRepository`: `current_user_can()`, `map_meta_cap()`, WP roles mapped to `admin`/`manager`/`sales`/`view_only` |
| Database | `Database` (`src/Infrastructure/Persistence/Database.php`) | `WpDatabase`: wraps `$wpdb`, implements `query()`/`execute()`/`insert()` using `$wpdb->prepare()` and `$wpdb->prefix` table names |
| Session | `Session` (`src/Infrastructure/Auth/Session.php`) | WP cookies / nonces / user meta instead of `$_SESSION` |
| CSRF | `Csrf` (`src/Infrastructure/Security/Csrf.php`) | WP nonces (`wp_nonce_field`, `check_admin_referer`, `wp_verify_nonce`) |
| Config | `config/app.php` (`$_ENV`) | `get_option('vendre_*')` / WP Settings API |
| Front controller | `public/index.php` | WP admin menu pages (`add_menu_page`) + `admin_url()` |
| Assets | `public/assets/` | `wp_enqueue_style`, `wp_enqueue_script`, `wp_localize_script` (csrf token, base URL, workspace id) |
| Migrations | `MigrationRunner` | `register_activation_hook()`: run each `.sql` through `$wpdb->query()`, record version in `wp_options` (`vendre_db_version`) |

### Authentication adapter details

The `User` entity (`src/Domain/Entities/User.php`) has: id, email,
passwordHash, name, role, isActive, createdAt, updatedAt.

The WP adapter (`WpAuthRepository::findById`, `findByEmail`,
`verifyPassword`) should:

- `findByEmail($email)`: `get_user_by('email', $email)` -> map WP user to `User`.
- `findById($id)`: `get_userdata($id)` -> map to `User`.
- `verifyPassword($user, $password)`: return `true` (WP already verified at login) or use `wp_check_password()`.
- `createUser`/`updateUser`/`deleteUser`: WP `wp_create_user`, `wp_update_user`, `wp_delete_user` (if you allow CRM-side user management; otherwise keep read-only).

Store the mapping between Vendre `user.id` and WordPress `user ID`. Simplest:
make `Vendre User.id` equal to the WordPress user ID (string), or keep a
mapping table.

### Authorization adapter details

`PermissionRepositoryInterface::can(User $user, string $action, string $resource, ?Workspace $workspace)`.

WP adapter: `current_user_can($capability)` where capability is derived from
`$action` + `$resource` (e.g. `vendre_edit_organization`). Use
`map_meta_cap` if you want custom capabilities. Workspace membership maps to
WP user meta or a custom `vendre_workspace_members` table (reused as-is).

---

## 4. Replacing standalone authentication with WordPress authentication

1. In `wp-content/plugins/vendre-crm/vendre-crm.php`, on `plugins_loaded` or
   `init`, instantiate `WpAuthRepository` and `WpPermissionRepository`
   instead of `UserRepository` / `PermissionRepository`.
2. Bind them into the same `Container` (or a WP-specific container).
3. The login form posts to WordPress (`wp_login_form()` or a custom handler
   calling `wp_signon()`). On success, set the Vendre session workspace id
   and redirect to the CRM dashboard page.
4. `AuthService::requireAuthentication()` continues to work because it calls
   `$authRepo->findById($session->userId())`, which the WP adapter resolves
   to the current WP user.
5. Logout: `wp_logout()` + clear Vendre session.

**Do not re-implement password hashing.** WordPress handles it. The `User`
entity's `passwordHash` field becomes informational for the dev engine.

---

## 5. Integrating WordPress user IDs

- Vendre `User.id` ↔ WordPress `user ID`. Use the WP user ID as the Vendre
  user id (cast to string), or maintain a mapping table.
- All `created_by`, `updated_by`, `owner_id`, `reviewed_by` fields store the
  WP user ID (string).
- Audit logs record the WP user ID.

---

## 6. Implementing WordPress capabilities

Map Vendre roles to WP capabilities:

| Vendre role | WP capability example |
|---|---|
| admin | `vendre_admin` (or `manage_options`) |
| manager | `vendre_manage` |
| sales | `vendre_edit_posts`-style custom cap |
| view_only | `vendre_read` |

In `WpPermissionRepository::can()`:

```php
$caps = [
  'view'    => 'vendre_read',
  'create'  => 'vendre_create',
  'edit'    => 'vendre_edit',
  'delete'  => 'vendre_delete',
  'convert' => 'vendre_convert',
  'import'  => 'vendre_import',
  'export'  => 'vendre_export',
];
return current_user_can($caps[$action] ?? 'vendre_read');
```

Add capabilities on activation via `$role->add_cap()` and register custom
roles with `add_role()`.

---

## 7. Integrating the database using `$wpdb`

Option A (recommended for simplicity): keep `Database` (PDO) but point it at
the WordPress database. The repository interfaces don't change.

Option B (full WP): build `WpDatabase` implementing the same methods using
`$wpdb`:

- `query($sql, $params)` -> `$wpdb->get_results($wpdb->prepare($sql, $params))`
- `execute($sql, $params)` -> `$wpdb->query($wpdb->prepare($sql, $params))`
- `insert($sql, $params)` -> `$wpdb->query(...)`, return `$wpdb->insert_id`
- Table names: prefix with `$wpdb->prefix` and use `vendre_` (e.g.,
  `$wpdb->prefix . 'vendre_organizations'`).

**Workspace isolation must be preserved:** every query still filters by
`workspace_id`. `$wpdb` does not remove that requirement.

---

## 8. Plugin activation and migrations

In `vendre-crm.php`:

```php
register_activation_hook(__FILE__, 'vendre_crm_activate');

function vendre_crm_activate() {
    global $wpdb;
    $migrations = plugin_dir_path(__FILE__) . 'src/Infrastructure/Persistence/Migrations/';
    $files = glob($migrations . '*.sql');
    sort($files);
    $version = get_option('vendre_db_version', 0);
    foreach ($files as $file) {
        $fileVersion = (int) preg_replace('/^(\d+)_.*/', '$1', basename($file));
        if ($fileVersion <= $version) continue;
        $sql = file_get_contents($file);
        // Split on semicolons, replace CHARSET/ENGINE if needed, run via $wpdb->query
        foreach (array_map('trim', preg_split('/;\s*[\r\n]+/', $sql)) as $stmt) {
            $stmt = preg_replace('/\s*--.*$/', '', $stmt);
            if (trim($stmt) === '') continue;
            $wpdb->query($stmt);
        }
        update_option('vendre_db_version', $fileVersion);
    }
    // Add capabilities / roles
}
```

On deactivation/uninstall, do **not** drop tables by default (preserve data);
offer an uninstall option to wipe.

---

## 9. Creating WordPress CRM pages

Register admin menu pages:

```php
add_action('admin_menu', function() {
    add_menu_page('VENDRE CRM', 'VENDRE CRM', 'vendre_read', 'vendre-crm-dashboard', 'vendre_crm_page_dashboard');
    add_submenu_page('vendre-crm-dashboard', 'Organizations', 'Organizations', 'vendre_read', 'vendre-crm-organizations', 'vendre_crm_page_organizations');
    // ... leads, deals, pipeline, tasks, reports, etc.
});
```

Each page callback:
1. Checks `current_user_can('vendre_read')`.
2. Gets/sets the active workspace id (WP user meta or a `vendre_workspace_members` table).
3. Bootstraps the Container (adapters) and calls the matching Application service.
4. Renders the existing PHP view (`require __DIR__ . '/src/Presentation/Views/...'`), passing data.

Keep views theme-independent: enqueue `public/assets/css/app.css` and
`public/assets/js/app.js` on these pages only.

---

## 10. Registering plugin assets

```php
add_action('admin_enqueue_scripts', function($hook) {
    if (str_starts_with($hook, 'toplevel_page_vendre-crm')) {
        wp_enqueue_style('vendre-crm-app', plugin_dir_url(__FILE__) . 'public/assets/css/app.css');
        wp_enqueue_script('vendre-crm-app', plugin_dir_url(__FILE__) . 'public/assets/js/app.js', [], null, true);
        wp_localize_script('vendre-crm-app', 'vendreCrm', [
            'csrfToken' => wp_create_nonce('vendre_crm'),
            'baseUrl' => admin_url('admin.php?page=vendre-crm-dashboard'),
        ]);
    }
});
```

---

## 11. Preserving workspace isolation

This is non-negotiable. After porting:

- Every CRM record still carries `workspace_id`.
- Every repository/list method filters `WHERE workspace_id = ?`.
- The active workspace id comes from the authenticated WP user's context
  (user meta), never from `$_GET`/`$_POST` alone.
- Search, reports, CSV exports all scoped to the active workspace.
- Imports set `workspace_id` from the session, never from the CSV.
- Changing a record ID in the URL to another workspace's record must return
  403/404, not the data.

Test this explicitly (see KATTEB_HANDOVER.md).

---

## 12. Preserving business rules

Do not rewrite or simplify these rules:

- Lead statuses: new / researching / contacted / qualified / unqualified /
  converted; conversion preserves lead history via `converted_deal_id`.
- Duplicate detection flags matches on email, phone, organization name,
  website domain, contact name; **never auto-merges**.
- Research records are user-entered only; never fabricated.
- Verification statuses: researched / partially_verified / verified.
- Pipeline stages configurable per workspace; default 8 stages seedable.
- Tasks: overdue = due date < today and not completed.
- CSV formula injection protection stays.
- Audit log appends for create/update/delete/convert/import/export.

The Application services (`src/Application/Services/`) encode these rules and
must be reused verbatim.

---

## 13. Testing theme independence

- The CRM views output their own HTML within `layout.php`; they do not rely
  on the active WordPress theme's templates.
- Test by activating a different theme (e.g., Twenty Twenty-Four) and
  confirming CRM pages still render and function.
- Enqueue CRM CSS/JS only on CRM admin pages to avoid theme conflicts.
- Avoid global CSS class names that clash with themes (all classes prefixed
  with `vendre-`).

---

## 14. Checklist for Katteb

- [ ] Copy engine `src/`, `config/`, `public/`, migrations into `vendre-crm` plugin.
- [ ] `composer install` in plugin to regenerate `vendor/autoload.php`.
- [ ] Build `WpAuthRepository` (auth adapter).
- [ ] Build `WpPermissionRepository` (capabilities adapter).
- [ ] Build `WpDatabase` (or keep PDO) (`$wpdb` adapter).
- [ ] Replace session with WP cookies/nonces.
- [ ] Replace CSRF with WP nonces.
- [ ] Build `vendre-crm.php` with activation hook + migrations + admin menu.
- [ ] Wire up controllers as admin page callbacks.
- [ ] Enqueue assets.
- [ ] Audit code + run PHPUnit tests (see KATTEB_HANDOVER.md).
- [ ] Verify workspace isolation cross-workspace.
- [ ] Test theme independence.
- [ ] Document any deviations.
