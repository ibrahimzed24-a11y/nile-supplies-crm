<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\WordPress;

use Vendre\Crm\Infrastructure\Persistence\Database;

/**
 * Database on top of $wpdb. Every value goes through $wpdb->prepare();
 * engine table names are mapped to {$wpdb->prefix}vendre_*.
 * Deleting a workspace or user (ON DELETE CASCADE) and DROP/TRUNCATE are
 * refused unless an admin has explicitly confirmed it.
 */
class WpDatabase extends Database
{
    public const TABLES = [
        'workspaces', 'users', 'workspace_members', 'organizations', 'contacts',
        'pipeline_stages', 'leads', 'deals', 'activities', 'tasks', 'notes',
        'research_records', 'duplicate_matches', 'audit_logs',
    ];

    private bool $cascadeDeleteConfirmed = false;

    public function __construct(private object $wpdb)
    {
        parent::__construct([]);
    }

    public function table(string $name): string
    {
        if ($name === 'vendre_migrations') {
            return $this->wpdb->prefix . 'vendre_migrations';
        }
        return in_array($name, self::TABLES, true) ? $this->wpdb->prefix . 'vendre_' . $name : $name;
    }

    public function confirmCascadeDelete(bool $confirmed): void
    {
        $this->cascadeDeleteConfirmed = $confirmed;
    }

    public function prefixTables(string $sql): string
    {
        return (string) preg_replace_callback(
            '/\b(FROM|JOIN|INTO|(?<!KEY )UPDATE|REFERENCES|TABLE(?:\s+IF\s+(?:NOT\s+)?EXISTS)?)(\s+)(`?)([A-Za-z_][A-Za-z0-9_]*)\3/i',
            function (array $m): string {
                $mapped = $this->table($m[4]);
                return $mapped === $m[4] ? $m[0] : $m[1] . $m[2] . $m[3] . $mapped . $m[3];
            },
            $sql
        );
    }

    /**
     * Replace ? or :name placeholders (outside quotes) with values escaped by $wpdb->prepare().
     *
     * @param array<int|string, mixed> $params
     */
    public function bind(string $sql, array $params = []): string
    {
        $sql = $this->prefixTables($sql);
        if ($params === []) {
            return $sql;
        }
        $positional = array_is_list($params);
        $out = '';
        $index = 0;
        $quote = null;
        $len = strlen($sql);
        for ($p = 0; $p < $len; $p++) {
            $c = $sql[$p];
            if ($quote !== null) {
                $out .= $c;
                if ($c === '\\' && $p + 1 < $len) {
                    $out .= $sql[++$p];
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
                $out .= $c;
                continue;
            }
            if ($c === '?' && $positional) {
                if (!array_key_exists($index, $params)) {
                    throw new \InvalidArgumentException('Missing value for placeholder #' . ($index + 1));
                }
                $out .= $this->literal($params[$index++]);
                continue;
            }
            if ($c === ':' && !$positional && preg_match('/\G:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $m, 0, $p)) {
                $key = $m[1];
                if (array_key_exists($key, $params)) {
                    $value = $params[$key];
                } elseif (array_key_exists(':' . $key, $params)) {
                    $value = $params[':' . $key];
                } else {
                    throw new \InvalidArgumentException('Missing value for :' . $key);
                }
                $out .= $this->literal($value);
                $p += strlen($m[0]) - 1;
                continue;
            }
            $out .= $c;
        }
        return $out;
    }

    public function query(string $sql, array $params = []): array
    {
        $sql = $this->bind($sql, $params);
        $rows = $this->wpdb->get_results($sql, 'ARRAY_A');
        $this->assertOk();
        return is_array($rows) ? array_values($rows) : [];
    }

    public function queryFirst(string $sql, array $params = []): ?array
    {
        return $this->query($sql, $params)[0] ?? null;
    }

    public function execute(string $sql, array $params = []): int
    {
        $sql = $this->bind($sql, $params);
        $this->guard($sql);
        $result = $this->wpdb->query($sql);
        if ($result === false) {
            throw new \RuntimeException('Database error: ' . (string) $this->wpdb->last_error);
        }
        return (int) $result;
    }

    public function insert(string $sql, array $params = []): string|int
    {
        $this->execute($sql, $params);
        return $this->wpdb->insert_id;
    }

    public function beginTransaction(): void
    {
        $this->wpdb->query('START TRANSACTION');
    }

    public function commit(): void
    {
        $this->wpdb->query('COMMIT');
    }

    public function rollBack(): void
    {
        $this->wpdb->query('ROLLBACK');
    }

    public function getPdo(): \PDO
    {
        throw new \LogicException('WpDatabase has no PDO connection; use query()/execute().');
    }

    private function literal(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value)) {
            return (string) $this->wpdb->prepare('%d', $value);
        }
        if (is_float($value)) {
            return (string) $this->wpdb->prepare('%f', $value);
        }
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        }
        return (string) $this->wpdb->prepare('%s', (string) $value);
    }

    private function guard(string $sql): void
    {
        if ($this->cascadeDeleteConfirmed) {
            return;
        }
        $p = preg_quote($this->wpdb->prefix . 'vendre_', '/');
        if (preg_match('/^\s*DELETE\s+FROM\s+`?' . $p . '(workspaces|users)`?(\s|$)/i', $sql)
            || preg_match('/^\s*(TRUNCATE|DROP\s+TABLE)\b[^;]*' . $p . '/i', $sql)) {
            throw new \RuntimeException('Blocked: this would delete VENDRE data (workspace/user deletes cascade). Needs explicit admin confirmation.');
        }
    }

    private function assertOk(): void
    {
        if ((string) $this->wpdb->last_error !== '') {
            throw new \RuntimeException('Database error: ' . (string) $this->wpdb->last_error);
        }
    }
}
