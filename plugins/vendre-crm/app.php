<?php

declare(strict_types=1);

/**
 * VENDRE CRM - Central application configuration.
 *
 * This file is the single source of truth for CRM configuration.
 * Katteb: when porting to WordPress, replace the $_ENV/$_SERVER reads
 * with WordPress options/get_option() calls, but keep the keys below.
 */

return [
    'app' => [
        'name' => 'VENDRE CRM',
        'version' => '1.0.0',
        'environment' => $_ENV['VENDRE_APP_ENV'] ?? 'development',
        'debug' => (bool) ($_ENV['VENDRE_APP_DEBUG'] ?? false),
        'timezone' => $_ENV['VENDRE_APP_TIMEZONE'] ?? 'UTC',
        'base_url' => $_ENV['VENDRE_APP_BASE_URL'] ?? 'http://localhost/vendre-crm',
    ],

    'database' => [
        'driver' => 'mysql',
        'host' => $_ENV['VENDRE_DB_HOST'] ?? '127.0.0.1',
        'port' => (int) ($_ENV['VENDRE_DB_PORT'] ?? 3306),
        'database' => $_ENV['VENDRE_DB_NAME'] ?? 'vendre_crm',
        'username' => $_ENV['VENDRE_DB_USER'] ?? 'vendre',
        'password' => $_ENV['VENDRE_DB_PASSWORD'] ?? '',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ],

    'session' => [
        'name' => 'vendre_session',
        'lifetime' => (int) ($_ENV['VENDRE_SESSION_LIFETIME'] ?? 3600),
        'secure' => (bool) ($_ENV['VENDRE_SESSION_SECURE'] ?? false),
        'httponly' => true,
        'samesite' => 'Lax',
    ],

    'security' => [
        'csrf_enabled' => true,
        'csrf_token_name' => 'vendre_csrf_token',
        'password_cost' => (int) ($_ENV['VENDRE_PASSWORD_COST'] ?? 12),
        'audit_log_enabled' => true,
    ],

    'workspace' => [
        'default_currencies' => ['USD', 'EUR', 'EGP', 'SAR', 'AED'],
    ],

    'pagination' => [
        'default_per_page' => 25,
        'max_per_page' => 100,
    ],

    'upload' => [
        'max_file_size' => (int) ($_ENV['VENDRE_MAX_UPLOAD'] ?? 10485760),
        'allowed_mime_types' => [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'application/pdf',
            'text/csv',
        ],
    ],

    'paths' => [
        'migrations' => __DIR__ . '/../database/migrations',
        'views' => __DIR__ . '/../src/Presentation/Views',
        'assets' => __DIR__ . '/../public/assets',
    ],
];
