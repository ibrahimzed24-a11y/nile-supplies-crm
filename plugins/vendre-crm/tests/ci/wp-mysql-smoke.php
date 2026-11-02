<?php

declare(strict_types=1);

// CI only: runs the WordPress migrations and the workspace isolation checks on the
// temporary MySQL service of GitHub Actions. Never point this at a real database.

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\Entities\Workspace;
use Vendre\Crm\Infrastructure\WordPress\WpDatabase;
use Vendre\Crm\Infrastructure\WordPress\WpMigrationRunner;
use Vendre\Crm\Infrastructure\WordPress\WpPermissionRepository;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function update_option(string $name, mixed $value): bool { return true; }
function user_can(int $userId, string $cap): bool { return true; }

final class CiWpdb
{
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;

    public function __construct(private PDO $pdo) {}

    public function prepare(string $format, mixed $value): string
    {
        return match ($format) {
            '%d' => (string) (int) $value,
            '%f' => (string) (float) $value,
            default => $this->pdo->quote((string) $value),
        };
    }

    public function get_results(string $sql, string $mode): ?array
    {
        $this->last_error = '';
        try {
            return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $this->last_error = $e->getMessage();
            return null;
        }
    }

    public function query(string $sql): int|false
    {
        $this->last_error = '';
        try {
            $n = $this->pdo->exec($sql);
            $this->insert_id = (int) $this->pdo->lastInsertId();
            return (int) $n;
        } catch (PDOException $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }
}

$pdo = new PDO((string) getenv('VENDRE_CI_DB_DSN'), (string) getenv('VENDRE_CI_DB_USER'), (string) getenv('VENDRE_CI_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db = new WpDatabase(new CiWpdb($pdo));
$failed = 0;
$check = static function (string $name, bool $ok) use (&$failed): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    $failed += $ok ? 0 : 1;
};

$runner = new WpMigrationRunner($db, dirname(__DIR__, 2) . '/src/Infrastructure/Persistence/Migrations');
$check('14 migrations applied', count($runner->run()) === 14);
$check('second run applies nothing', $runner->run() === []);
$tables = $pdo->query("SHOW TABLES LIKE 'wp\\_vendre\\_%'")->fetchAll(PDO::FETCH_COLUMN);
$check('15 prefixed tables (14 + migrations)', count($tables) === 15);

$db->execute("INSERT INTO workspaces (id, name, slug, code, is_active) VALUES ('ws-a', 'VENDRE Sales', 'vendre-sales', 'VS', 1), ('ws-b', 'Agency Sales', 'agency-sales', 'AS', 1)");
$db->execute("INSERT INTO users (id, email, password_hash, name, role, is_active) VALUES ('7', 'sales@example.test', '', 'Sales', 'sales', 1)");
$db->execute("INSERT INTO workspace_members (id, workspace_id, user_id, role) VALUES ('m-1', 'ws-a', '7', 'sales')");

$perm = new WpPermissionRepository($db);
$user = new User('7', 'sales@example.test', '', 'Sales', 'sales', true, new DateTimeImmutable());
$now = new DateTimeImmutable();
$wsA = new Workspace('ws-a', 'VENDRE Sales', 'vendre-sales', 'VS', true, $now);
$wsB = new Workspace('ws-b', 'Agency Sales', 'agency-sales', 'AS', true, $now);
$ids = array_map(static fn (Workspace $w): string => $w->id, $perm->workspacesFor($user));
$check('sales user sees only VENDRE Sales', $ids === ['ws-a']);
$check('member of ws-a', $perm->isMember('7', 'ws-a'));
$check('not a member of ws-b', !$perm->isMember('7', 'ws-b'));
$check('sales can view in ws-a', $perm->can($user, 'view', 'lead', $wsA));
$check('sales cannot delete in ws-a', !$perm->can($user, 'delete', 'lead', $wsA));
$check('no access to ws-b', !$perm->can($user, 'view', 'lead', $wsB));
try {
    $db->execute("DELETE FROM workspaces WHERE id = 'ws-b'");
    $check('workspace delete blocked without confirmation', false);
} catch (RuntimeException $e) {
    $check('workspace delete blocked without confirmation', true);
}
$check('both workspaces still exist', (int) $pdo->query('SELECT COUNT(*) FROM wp_vendre_workspaces')->fetchColumn() === 2);

exit($failed === 0 ? 0 : 1);
