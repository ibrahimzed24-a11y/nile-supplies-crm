# VENDRE CRM - Security

## Authentication (standalone dev)

- Passwords are hashed with `password_hash()` (`PASSWORD_DEFAULT`, bcrypt/argon2) and verified with `password_verify()`.
- Passwords are never stored in plain text or logged.
- Sessions use `session_regenerate_id(true)` on login, strict mode, HttpOnly, SameSite=Lax cookies.
- Inactive accounts cannot log in.

**Katteb:** replace `AuthRepositoryInterface` + `UserRepository` with a WordPress authentication adapter (`wp_authenticate`, `wp_get_current_user`). Do not re-implement password hashing; use WordPress's.

## Authorization

- Every repository query is scoped by `workspace_id` (server-side).
- `PermissionRepositoryInterface` enforces role-based actions per workspace:
  - `admin`: all actions.
  - `manager`: view, create, edit, delete, convert, import, export.
  - `sales`: view, create, edit, convert.
  - `view_only`: view.
- Cross-workspace access by changing an identifier is rejected (`get*` returns null; `update`/`delete` throw).
- Search, reports, and CSV exports respect workspace permissions.
- Imports cannot assign unauthorized workspace ownership (workspace comes from session, not input).
- Missing workspace context fails safely (redirects to workspace picker).

## Input validation & output escaping

- All input validated in application services (required fields, email via `FILTER_VALIDATE_EMAIL`, URL via `FILTER_VALIDATE_URL`, probability 0-100, etc.).
- All SQL uses prepared statements via PDO (`ATTR_EMULATE_PREPARES => false`).
- Output escaped with `htmlspecialchars(ENT_QUOTES)` in views.
- CSV cells sanitized against formula injection (`=`, `+`, `-`, `@`, tab, ESC prefixes are tab-prefixed); CSV output follows RFC 4180.

## CSRF

- `Csrf` generates per-session tokens; validated on all state-changing POST requests.
- Token rendered as hidden input and meta tag.

## Audit logging

- `AuditLogRepository::log()` records action, entity, old/new values (JSON), user, IP, timestamp per workspace.
- Logs are append-only (no update/delete of audit rows in this version).

## File handling

- No file uploads/attachments in this version beyond CSV import (validated mime, size limit). Katteb should add secure storage if attachments are added.

## Error handling

- Exceptions caught at the front controller; debug details only when `VENDRE_APP_DEBUG=1`. Production shows a generic message. No stack traces or secrets exposed.

## Secrets

- No secrets in source. DB credentials via `.env` (never committed). `config/app.php` reads `$_ENV` only.
