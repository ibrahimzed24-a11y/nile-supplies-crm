<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\WordPress;

use Vendre\Crm\Infrastructure\Persistence\Migrations\SqlStatementSplitter;

/**
 * Runs the engine's .sql migrations through $wpdb (via WpDatabase) and records
 * them in {$wpdb->prefix}vendre_migrations. Stops at the first failure.
 */
class WpMigrationRunner
{
    public function __construct(private WpDatabase $db, private string $migrationsDir) {}

    /** @return list<string> versions applied in this run */
    public function run(): array
    {
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS `vendre_migrations` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `version` varchar(64) NOT NULL,
  `migration` varchar(255) NOT NULL,
  `batch` int(11) NOT NULL DEFAULT 1,
  `migrated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `vendre_migrations_version_unique` (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $applied = array_column($this->db->query('SELECT `version` FROM `vendre_migrations`'), 'version');
        $files = glob(rtrim($this->migrationsDir, '/') . '/*.sql') ?: [];
        sort($files);
        $batch = 1 + (int) ($this->db->queryFirst('SELECT MAX(`batch`) AS b FROM `vendre_migrations`')['b'] ?? 0);
        $ran = [];
        foreach ($files as $file) {
            $version = preg_match('/^(\d+)_/', basename($file), $m) ? $m[1] : basename($file);
            if (in_array($version, $applied, true)) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException('Cannot read migration file: ' . basename($file));
            }
            try {
                $statements = SqlStatementSplitter::split($sql);
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException(sprintf('Migration %s cannot be parsed: %s', $version, $e->getMessage()), 0, $e);
            }
            if ($statements === []) {
                throw new \RuntimeException(sprintf('Migration %s contains no executable statements.', $version));
            }
            foreach ($statements as $n => $statement) {
                try {
                    $this->db->execute($statement);
                } catch (\Throwable $e) {
                    throw new \RuntimeException(sprintf('Migration %s failed at statement %d of %d: %s', $version, $n + 1, count($statements), $e->getMessage()), 0, $e);
                }
            }
            $this->db->execute(
                'INSERT INTO `vendre_migrations` (`version`, `migration`, `batch`) VALUES (?, ?, ?)',
                [$version, basename($file), $batch]
            );
            if (function_exists('update_option')) {
                update_option('vendre_db_version', $version);
            }
            $ran[] = $version;
        }
        return $ran;
    }
}
