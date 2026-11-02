<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Migrations;

use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\Migrations\Migration;

/**
 * Runs versioned SQL migrations and tracks them in a migrations table.
 *
 * Katteb: when porting to WordPress, keep the migration .sql files and
 * run them via $wpdb on activation; record the version in a wp_options
 * or custom table instead of vendre_migrations.
 */
class MigrationRunner
{
    public function __construct(private Database $db, private string $migrationsDir)
    {
    }

    /**
     * Ensure the migrations tracking table exists and run pending migrations.
     */
    public function run(): array
    {
        $this->ensureTrackingTable();

        $applied = $this->appliedMigrations();
        $files = $this->migrationFiles();
        $ran = [];

        foreach ($files as $file) {
            $version = $this->versionFromFile($file);
            if (in_array($version, $applied, true)) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException(sprintf('Cannot read migration file: %s', $file));
            }
            // Split on semicolons, ignore empty.
            $statements = array_map('trim', preg_split('/;\s*[\r\n]+/', $sql));
            $this->db->beginTransaction();
            try {
                foreach ($statements as $stmt) {
                    if ($stmt === '' || str_starts_with($stmt, '--')) {
                        continue;
                    }
                    // Remove trailing comment lines
                    $stmt = preg_replace('/\s*--.*$/', '', $stmt);
                    if (trim($stmt) === '') {
                        continue;
                    }
                    $this->db->execute($stmt);
                }
                $this->db->execute(
                    'INSERT INTO `vendre_migrations` (`version`, `migration`, `batch`) VALUES (?, ?, ?)',
                    [$version, basename($file), 1]
                );
                $this->db->commit();
                $ran[] = $version;
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw new \RuntimeException(sprintf('Migration %s failed: %s', $version, $e->getMessage()), (int) $e->getCode(), $e);
            }
        }

        return $ran;
    }

    public function appliedMigrations(): array
    {
        $rows = $this->db->query('SELECT `version` FROM `vendre_migrations` ORDER BY `version`');
        return array_column($rows ?? [], 'version');
    }

    /**
     * @return list<string> full paths sorted by version
     */
    private function migrationFiles(): array
    {
        $files = [];
        foreach (glob($this->migrationsDir . '/*.sql') as $file) {
            $files[] = $file;
        }
        sort($files);
        return $files;
    }

    private function versionFromFile(string $file): string
    {
        $name = basename($file);
        if (preg_match('/^(\d+)_/', $name, $m)) {
            return $m[1];
        }
        return $name;
    }

    private function ensureTrackingTable(): void
    {
        $this->db->execute(<<<'SQL'
CREATE TABLE IF NOT EXISTS `vendre_migrations` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `version` varchar(64) NOT NULL,
  `migration` varchar(255) NOT NULL,
  `batch` int(11) NOT NULL DEFAULT 1,
  `migrated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `vendre_migrations_version_unique` (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL
        );
    }
}
