<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Unit\WordPress;

use PHPUnit\Framework\TestCase;
use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;
use Vendre\Crm\Infrastructure\WordPress\Roles;
use Vendre\Crm\Infrastructure\WordPress\WpDatabase;

final class WpDatabaseTest extends TestCase
{
    private object $wpdb;

    /** @param array<string, int> $counts rows per table that COUNT(*) reports */
    private function db(array $counts = []): WpDatabase
    {
        $wpdb = new class ($counts) {
            public string $prefix = 'wp_';
            public string $last_error = '';
            public int $insert_id = 0;
            /** @var list<string> */
            public array $queries = [];
            public function __construct(public array $counts) {}
            public function prepare(string $format, mixed $value): string
            {
                return match ($format) {
                    '%d' => (string) (int) $value,
                    '%f' => (string) (float) $value,
                    default => "'" . addslashes((string) $value) . "'",
                };
            }
            public function query(string $sql): int { $this->queries[] = $sql; return 1; }
            public function get_results(string $sql, string $mode): array
            {
                if (preg_match('/^SELECT COUNT\(\*\) AS n FROM `wp_vendre_(\w+)`/', $sql, $m) === 1) {
                    return [['n' => (string) ($this->counts[$m[1]] ?? 0)]];
                }
                return [];
            }
        };
        $this->wpdb = $wpdb;
        return new WpDatabase($wpdb);
    }

    public function testPositionalBindEscapesAndPrefixes(): void
    {
        $sql = $this->db()->bind('SELECT * FROM `organizations` WHERE `workspace_id` = ? AND `name` = ? AND `deleted_at` IS NULL LIMIT ?', ['ws-a', "O'Neil", 5]);
        self::assertSame("SELECT * FROM `wp_vendre_organizations` WHERE `workspace_id` = 'ws-a' AND `name` = 'O\\'Neil' AND `deleted_at` IS NULL LIMIT 5", $sql);
    }

    public function testNamedBindIgnoresQuotedPlaceholders(): void
    {
        $sql = $this->db()->bind("SELECT '?' AS q FROM tasks WHERE id = :id", ['id' => '1 OR 1=1']);
        self::assertSame("SELECT '?' AS q FROM wp_vendre_tasks WHERE id = '1 OR 1=1'", $sql);
    }

    public function testColumnNamedLikeATableIsNotPrefixed(): void
    {
        self::assertSame('SELECT `notes` FROM wp_vendre_deals', $this->db()->bind('SELECT `notes` FROM deals'));
    }

    public function testRawWorkspaceDeleteIsBlocked(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->db()->execute('DELETE FROM `workspaces` WHERE `id` = ?', ['ws-a']);
    }

    public function testRawUserDeleteIsBlocked(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->db()->execute('DELETE FROM `users` WHERE `id` = ?', ['7']);
    }

    public function testTruncateAndDropAreAlwaysBlocked(): void
    {
        $db = $this->db();
        foreach (['TRUNCATE TABLE `organizations`', 'DROP TABLE `leads`', 'DROP TABLE IF EXISTS `workspaces`'] as $sql) {
            try {
                $db->execute($sql);
                self::fail('Not blocked: ' . $sql);
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('TRUNCATE or DROP', $e->getMessage());
            }
        }
        self::assertSame([], $this->wpdb->queries);
    }

    public function testDeleteWorkspaceRefusedWhileItHasRecords(): void
    {
        $db = $this->db(['organizations' => 3]);
        try {
            $db->deleteWorkspace('ws-a');
            self::fail('Workspace with records was deleted.');
        } catch (DeletionBlockedException $e) {
            self::assertSame(['organizations' => 3], $e->counts);
            self::assertStringContainsString('organizations: 3', $e->getMessage());
        }
        self::assertSame([], $this->wpdb->queries);
    }

    public function testDeleteWorkspaceAllowedWhenEmptyAndOnlyOnce(): void
    {
        $db = $this->db();
        self::assertSame(1, $db->deleteWorkspace('ws-a'));
        self::assertSame(["DELETE FROM `wp_vendre_workspaces` WHERE `id` = 'ws-a'"], $this->wpdb->queries);
        $this->expectException(\RuntimeException::class);
        $db->execute('DELETE FROM `workspaces` WHERE `id` = ?', ['ws-b']);
    }

    public function testDeleteUserRefusedWhileItHasRecords(): void
    {
        $db = $this->db(['audit_logs' => 2]);
        $this->expectException(DeletionBlockedException::class);
        $db->deleteUser('7');
    }

    public function testMigrationsTable(): void
    {
        self::assertSame('wp_vendre_migrations', $this->db()->table('vendre_migrations'));
    }

    public function testRoleMatrix(): void
    {
        self::assertTrue(Roles::allows('sales', 'create'));
        self::assertFalse(Roles::allows('sales', 'delete'));
        self::assertFalse(Roles::allows('view_only', 'edit'));
        self::assertTrue(Roles::allows('admin', 'delete'));
        self::assertSame('vendre_manage_workspaces', Roles::capFor('manage'));
        self::assertArrayNotHasKey('vendre_delete', Roles::capsFor('sales'));
    }
}
