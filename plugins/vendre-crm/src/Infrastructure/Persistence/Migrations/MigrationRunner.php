<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Migrations;

use Vendre\Crm\Infrastructure\Persistence\Database;

/**
 * Engine runner: applies the versioned .sql migrations through the plain PDO
 * Database (standalone app and tests) and tracks them in vendre_migrations.
 * The WordPress plugin does not use it; it runs WpMigrationRunner on
 * activation. Both split files with SqlStatementSplitter.
 */
class MigrationRunner
{
    public function __construct(protected Database $db, protected string $migrationsDir)
    {
    }

    /**
     * Ensure the migrations tracking table exists and run pending migrations
     * in version order. A migration is recorded only after all its
     * statements ran; a failure names the file and the statement.
     *
     * @return list<string> versions applied in this run
     */
    public function run(): array
    {
        $this->ensureTrackingTable();

        $applied = $this->appliedMigrations();
        $ran = [];

        foreach ($this->migrationFiles() as $file) {
            $version = $this->versionFromFile($file);
            if (in_array($version, $applied, true)) {
                continue;
            }
            $name = basename($file);
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException(sprintf('Cannot read migration file: %s', $name));
            }
            try {
                $statements = SqlStatementSplitter::split($sql);
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException(sprintf('Migration %s (%s) cannot be parsed: %s', $version, $name, $e->getMessage()), 0, $e);
            }
            if ($statements === []) {
                throw new \RuntimeException(sprintf('Migration %s (%s) contains no executable statements.', $version, $name));
            }

            $this->db->beginTransaction();
            $index = 0;
            try {
                foreach ($statements as $index => $stmt) {
                    $this->db->execute($stmt);
                }
                $this->db->execute(
                    'INSERT INTO `vendre_migrations` (`version`, `migration`, `batch`) VALUES (?, ?, ?)',
                    [$version, $name, 1]
                );
                // MySQL DDL commits implicitly; only commit what is still open.
                if ($this->db->getPdo()->inTransaction()) {
                    $this->db->commit();
                }
                $ran[] = $version;
            } catch (\Throwable $e) {
                if ($this->db->getPdo()->inTransaction()) {
                    $this->db->rollBack();
                }
                throw new \RuntimeException(sprintf(
                    'Migration %s (%s) failed at statement %d of %d: %s. Statement: %s',
                    $version,
                    $name,
                    $index + 1,
                    count($statements),
                    $e->getMessage(),
                    self::excerpt($statements[$index])
                ), 0, $e);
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
        $files = glob($this->migrationsDir . '/*.sql') ?: [];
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

    private static function excerpt(string $stmt): string
    {
        $flat = (string) preg_replace('/\s+/', ' ', $stmt);
        return strlen($flat) > 160 ? substr($flat, 0, 160) . '...' : $flat;
    }

    protected function ensureTrackingTable(): void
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
