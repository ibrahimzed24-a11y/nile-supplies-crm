<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Unit\WordPress;

use PHPUnit\Framework\TestCase;
use Vendre\Crm\Infrastructure\WordPress\Roles;
use Vendre\Crm\Infrastructure\WordPress\WpDatabase;

final class WpDatabaseTest extends TestCase
{
    private function db(): WpDatabase
    {
        $wpdb = new class {
            public string $prefix = 'wp_';
            public string $last_error = '';
            public int $insert_id = 0;
            public function prepare(string $format, mixed $value): string
            {
                return match ($format) {
                    '%d' => (string) (int) $value,
                    '%f' => (string) (float) $value,
                    default => "'" . addslashes((string) $value) . "'",
                };
            }
            public function query(string $sql): int { return 1; }
            public function get_results(string $sql, string $mode): array { return []; }
        };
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

    public function testWorkspaceDeleteNeedsConfirmation(): void
    {
        $db = $this->db();
        $this->expectException(\RuntimeException::class);
        $db->execute('DELETE FROM `workspaces` WHERE `id` = ?', ['ws-a']);
    }

    public function testWorkspaceDeleteAllowedAfterConfirmation(): void
    {
        $db = $this->db();
        $db->confirmCascadeDelete(true);
        self::assertSame(1, $db->execute('DELETE FROM `workspaces` WHERE `id` = ?', ['ws-a']));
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
