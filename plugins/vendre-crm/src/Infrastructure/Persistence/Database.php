<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence;

use PDO;
use PDOException;

/**
 * Database connection wrapper around PDO.
 *
 * Katteb: when porting to WordPress, replace this with a $wpdb-backed
 * implementation that implements the same getPdo()/query()/execute()
 * contract, or keep PDO if $wpdb is wrapped. The repository interfaces
 * above this layer must not change.
 */
class Database
{
    public const DEFAULT_CHARSET = 'utf8mb4';

    private ?PDO $pdo = null;

    /** True only while deleteWorkspace()/deleteUser() run their checked DELETE. */
    protected bool $deleteChecked = false;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private array $config)
    {
    }

    /**
     * Get (or create) the PDO connection.
     */
    public function getPdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $charset = $this->charset();

        // Allow a full DSN override (useful for SQLite in tests).
        if (!empty($this->config['dsn'])) {
            $dsn = (string) $this->config['dsn'];
        } else {
            foreach (['host', 'database'] as $key) {
                if (!isset($this->config[$key]) || $this->config[$key] === '') {
                    throw new \InvalidArgumentException(sprintf('Database config is missing "%s".', $key));
                }
            }
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $this->config['host'],
                (int) ($this->config['port'] ?? 3306),
                $this->config['database'],
                $charset
            );
        }

        try {
            $this->pdo = new PDO($dsn, $this->config['username'] ?? null, $this->config['password'] ?? null, self::connectionOptions($dsn, $charset));
        } catch (PDOException $e) {
            throw new \RuntimeException(sprintf('Database connection failed: %s', $e->getMessage()), (int) $e->getCode(), $e);
        }

        return $this->pdo;
    }

    /**
     * PDO options for a DSN. MySQL-only attributes are added only for a mysql: DSN:
     * other drivers read the same attribute numbers as their own settings
     * (SQLite takes 1002 as an int flag and throws a TypeError on the SET NAMES string).
     *
     * @return array<int, mixed>
     */
    public static function connectionOptions(string $dsn, string $charset): array
    {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        if (strncasecmp($dsn, 'mysql:', 6) === 0 && defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = 'SET NAMES ' . $charset;
        }
        return $options;
    }

    /**
     * The configured charset, utf8mb4 when none is set. It is concatenated into
     * SET NAMES, so only a plain charset name is accepted.
     */
    private function charset(): string
    {
        $charset = (string) ($this->config['charset'] ?? self::DEFAULT_CHARSET);
        if (preg_match('/^[A-Za-z0-9_]+$/', $charset) !== 1) {
            throw new \InvalidArgumentException('Invalid database charset.');
        }
        return $charset;
    }

    /**
     * Execute a prepared SELECT and return all rows.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function query(string $sql, array $params = []): array
    {
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Execute a prepared SELECT and return the first row, or null.
     */
    public function queryFirst(string $sql, array $params = []): ?array
    {
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Execute a prepared INSERT/UPDATE/DELETE and return the row count.
     *
     * @param array<string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * Execute a prepared INSERT and return the last insert id.
     *
     * @param array<string, mixed> $params
     */
    public function insert(string $sql, array $params = []): string|int
    {
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute($params);
        return $this->getPdo()->lastInsertId();
    }

    /**
     * Delete a workspace that has no records. Throws DeletionBlockedException
     * (with the counts) while anything still belongs to it.
     */
    public function deleteWorkspace(string $workspaceId): int
    {
        (new ReferenceGuard($this))->assertWorkspaceDeletable($workspaceId);
        return $this->runCheckedDelete('DELETE FROM `workspaces` WHERE `id` = ?', [$workspaceId]);
    }

    /**
     * Delete a user that has no records. Throws DeletionBlockedException
     * (with the counts) while anything still points at the user.
     */
    public function deleteUser(string $userId): int
    {
        (new ReferenceGuard($this))->assertUserDeletable($userId);
        return $this->runCheckedDelete('DELETE FROM `users` WHERE `id` = ?', [$userId]);
    }

    /**
     * @param array<int, mixed> $params
     */
    private function runCheckedDelete(string $sql, array $params): int
    {
        $this->deleteChecked = true;
        try {
            return $this->execute($sql, $params);
        } finally {
            $this->deleteChecked = false;
        }
    }

    /**
     * Begin a transaction.
     */
    public function beginTransaction(): void
    {
        $this->getPdo()->beginTransaction();
    }

    /**
     * Commit a transaction.
     */
    public function commit(): void
    {
        $this->getPdo()->commit();
    }

    /**
     * Roll back a transaction.
     */
    public function rollBack(): void
    {
        $this->getPdo()->rollBack();
    }

    private int $txDepth = 0;

    /**
     * Run $work in one transaction: it commits when $work returns and rolls back
     * every write when $work throws. A nested call joins the outer transaction and
     * only the outermost call commits or rolls back. It uses beginTransaction(),
     * commit() and rollBack(), so the PDO connection and the $wpdb adapter
     * (START TRANSACTION / COMMIT / ROLLBACK) behave the same way.
     */
    public function transactional(callable $work): mixed
    {
        if ($this->txDepth > 0) {
            $this->txDepth++;
            try {
                return $work();
            } finally {
                $this->txDepth--;
            }
        }
        $this->beginTransaction();
        $this->txDepth = 1;
        try {
            $result = $work();
            $this->txDepth = 0;
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->txDepth = 0;
            try {
                $this->rollBack();
            } catch (\Throwable) {
                // keep the original error
            }
            throw $e;
        }
    }

    /**
     * Quote an identifier (table/column name) safely for MySQL.
     */
    public function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * Get the underlying PDO instance (advanced use only).
     */
    public function pdo(): PDO
    {
        return $this->getPdo();
    }
}
