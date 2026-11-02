# VENDRE CRM

Independent sales management CRM engine, built in PHP 8.2+, designed to be packaged later into the WordPress plugin `vendre-crm` (integration handled by Katteb).

## Architecture

The codebase is separated into layers:
- `src/Domain` - Entities and repository interfaces (business rules, DB-agnostic)
- `src/Application` - Application services (use cases, DTOs)
- `src/Infrastructure` - PDO database, repositories, authentication, security
- `src/Presentation` - Controllers and PHP views
- `src/Routing` - Simple router
- `config/app.php` - Centralized configuration
- `public/index.php` - Front controller

## Requirements

- PHP 8.2 or newer
- PDO MySQL extension (`pdo_mysql`)
- Composer (for autoloading and PHPUnit)

## Setup

```bash
cd vendre-crm
composer install
cp .env.example .env
# Edit .env with your database credentials

# Run migrations
php vendor/bin/phpunit --version   # confirm PHPUnit installed
```

Database migrations live in `src/Infrastructure/Persistence/Migrations/`. Run them with the `MigrationRunner`:

```php
$runner = new \Vendre\Crm\Infrastructure\Persistence\Migrations\MigrationRunner($db, __DIR__ . '/../src/Infrastructure/Persistence/Migrations');
$runner->run();
```

## WordPress integration

See `WORDPRESS_INTEGRATION_GUIDE.md` and `KATTEB_HANDOVER.md`.

## Tests

```bash
composer install --dev
vendor/bin/phpunit
```

Note: PHP/MySQL are not installed in this build environment; the code was written to PHP 8.2+ syntax and validated with PHP 8.2 via Docker (integration tests use an in-memory SQLite database). Validate against real MySQL before production use.

## Known limitations

- Standalone authentication (`users` table, `password_hash`) is for development only and must be replaced with a WordPress authentication adapter on port (see `WORDPRESS_INTEGRATION_GUIDE.md`).
- No file attachments beyond CSV import; add secure storage if attachments are needed.
- The dashboard won/lost counts are computed from pipeline stage flags (`is_closed_won` / `is_closed_lost`).
- Research records are user-entered only; the system never fabricates research results.
- Duplicate detection flags matches for manual review; nothing is merged automatically.
