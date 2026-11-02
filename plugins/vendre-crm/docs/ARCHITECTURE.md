# VENDRE CRM - Architecture

VENDRE is an independent sales management CRM engine built in PHP 8.2+.
It is designed to be packaged later into the WordPress plugin `vendre-crm`
(integration handled by Katteb). No WordPress code is used at this stage.

## Goals

- Complete CRM engine, not a prototype.
- Business rules independent of database driver and presentation framework.
- Strict workspace data isolation (server-side enforced).
- WordPress-conversion ready via adapters (auth, permissions, database, routing).
- Minimal, modern, professional UI decoupled from business logic.

## Layered architecture

```
src/
  Domain/
    Entities/          Rich domain entities (Organization, Contact, Lead, Deal, ...)
    RepositoryInterfaces/  Repository contracts (DB-agnostic)
    (Events, Exceptions)
  Application/
    DTOs/              Input data transfer objects
    Services/          Application/business logic (use cases)
  Infrastructure/
    Persistence/       PDO Database, migrations, concrete repositories
    Auth/              Session, CSRF, Request, Response
    Security/          CSRF protection
  Presentation/
    Controllers/       HTTP controllers (thin, delegate to services)
    Views/             PHP view templates
  Routing/             Simple router
config/
  app.php              Centralized configuration
public/
  index.php            Front controller
  assets/css/app.js    Modular CSS + JS
tests/
  Unit/Integration     PHPUnit tests
```

### 1. Domain layer
Entities and repository interfaces. Contains no framework, no HTTP, no SQL.
Defines the business rules (e.g., lead conversion preserves history,
duplicate matches are never auto-merged).

### 2. Application/business logic layer
Application services (`Application/Services`) orchestrate repositories,
validate input, and write audit logs. Controllers call services; services
never know about HTTP.

### 3. Database/repository layer
`Infrastructure/Persistence/Database` is a thin PDO wrapper using prepared
statements (SQL injection prevention). Each repository extends `BaseRepository`
and always scopes queries with `workspace_id`. Concrete repositories live here.

### 4. Presentation layer
Controllers translate HTTP requests into service calls and render views.
Views are plain PHP templates using a shared `layout.php`. No business logic
in templates.

### 5. Authentication and authorization layer
- `AuthRepositoryInterface` / `UserRepository` - standalone auth (dev).
- `PermissionRepositoryInterface` / `PermissionRepository` - role-based
  permissions per workspace.
- `Session` - session + workspace context.
- `Csrf` - double-submit CSRF tokens.

### 6. Infrastructure layer
Database, migrations, repositories, session, CSRF.

## Workspace isolation

Every CRM record has `workspace_id`. Repository methods `findByWorkspace()`
always add `WHERE workspace_id = ?`. Services accept a `$workspaceId` and
reject cross-workspace access (`getOrganization` returns null if the record's
workspace does not match). Missing workspace context fails safely (redirects
to workspace picker; no data exposed).

## WordPress-conversion readiness

Katteb will port this into `vendre-crm`. The components needing adapters:

| Component | Standalone (now) | WordPress adapter (Katteb) |
|---|---|---|
| Authentication | `AuthRepositoryInterface` + `UserRepository` (password_verify) | WP `wp_authenticate`, `wp_get_current_user`, user meta |
| Authorization | `PermissionRepositoryInterface` | WP capabilities (`current_user_can`, `map_meta_cap`, roles) |
| Database | PDO/MySQL via `Database` | `$wpdb` with `wp_` prefix (or keep PDO wrapped) |
| Sessions | PHP `$_SESSION` | WP user cookies / nonces / transients |
| CSRF | `Csrf` session tokens | WP nonces (`wp_nonce_field`, `check_admin_referer`) |
| Routing | `Router` + `index.php` front controller | WP admin menu pages + `admin_url()` / REST endpoints |
| Config | `config/app.php` `$_ENV` | `get_option()` / WP settings API |
| Assets | `public/assets/` | `wp_enqueue_style` / `wp_enqueue_script` |
| Migrations | `MigrationRunner` | `register_activation_hook` + `$wpdb` queries |

The repository interfaces, domain entities, application services, and DTOs
can be reused directly with no changes. Controllers/views can be reused as
admin page callbacks or replaced with WP admin UI.

No WordPress functionality is faked in this engine.

## Naming conventions

- IDs: `char(36)` UUID strings.
- Timestamps: `created_at`, `updated_at` (ISO-8601 strings).
- Soft behavior: related records use `ON DELETE SET NULL`/`CASCADE`; audit
  logs are immutable append-only.
- Tables use singular names (`organizations`, `contacts`, ...).
