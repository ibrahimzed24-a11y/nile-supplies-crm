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
    private ?PDO $pdo = null;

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

        // Allow a full DSN override (useful for SQLite in tests).
        if (!empty($this->config['dsn'])) {
            $dsn = $this->config['dsn'];
        } else {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $this->config['host'],
                $this->config['port'],
                $this->config['database'],
                $this->config['charset']
            );
        }

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = 'SET NAMES ' . $this->config['charset'];
        }

        try {
            $this->pdo = new PDO($dsn, $this->config['username'] ?? null, $this->config['password'] ?? null, $options);
        } catch (PDOException $e) {
            throw new \RuntimeException(sprintf('Database connection failed: %s', $e->getMessage()), (int) $e->getCode(), $e);
        }

        return $this->pdo;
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
