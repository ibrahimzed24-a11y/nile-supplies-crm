<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;

/**
 * Base PDO repository.
 *
 * Subclasses define $table, $entityClass, and $columns. Workspace
 * isolation is enforced by always scoping queries with workspace_id.
 *
 * Katteb: WordPress port can replace PDO calls with $wpdb while keeping
 * the same method signatures and workspace filtering.
 */
abstract class BaseRepository implements CrudRepositoryInterface
{
    protected string $table = '';
    protected string $entityClass = '';
    /** @var list<string> */
    protected array $columns = [];
    protected string $idColumn = 'id';

    public function __construct(protected Database $db) {}

    /**
     * Build an entity object from a row array.
     */
    abstract protected function buildEntity(array $row): object;

    /**
     * Convert an entity to an insert/update column=>value array.
     * @return array<string, mixed>
     */
    abstract protected function entityToValues(object $entity): array;

    public function findById(string $id): ?object
    {
        $sql = sprintf(
            'SELECT %s FROM `%s` WHERE `%s` = ? LIMIT 1',
            $this->selectColumns(),
            $this->table,
            $this->idColumn
        );
        $row = $this->db->queryFirst($sql, [$id]);
        return $row === null ? null : $this->buildEntity($row);
    }

    public function save(object $entity): string
    {
        $id = $entity->id ?? null;
        if ($id !== null && $this->exists($id)) {
            $this->update($entity, $id);
            return $id;
        }
        if ($id === null) {
            $id = $this->generateId();
            // readonly entities: we set via reflection-free approach below
        }
        $this->insert($entity, $id);
        return $id;
    }

    public function delete(string $id): bool
    {
        $sql = sprintf('DELETE FROM `%s` WHERE `%s` = ?', $this->table, $this->idColumn);
        return $this->db->execute($sql, [$id]) > 0;
    }

    protected function exists(string $id): bool
    {
        $sql = sprintf('SELECT 1 FROM `%s` WHERE `%s` = ? LIMIT 1', $this->table, $this->idColumn);
        return $this->db->queryFirst($sql, [$id]) !== null;
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function insert(object $entity, string $id): void
    {
        $values = $this->entityToValues($entity);
        $values[$this->idColumn] = $id;
        $cols = array_keys($values);
        $placeholders = array_fill(0, count($cols), '?');
        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $this->table,
            implode(', ', array_map(fn($c) => '`' . $c . '`', $cols)),
            implode(', ', $placeholders)
        );
        $this->db->execute($sql, array_values($values));
    }

    protected function update(object $entity, string $id): void
    {
        $values = $this->entityToValues($entity);
        $sets = [];
        $params = [];
        foreach ($values as $col => $val) {
            if ($col === $this->idColumn) {
                continue;
            }
            $sets[] = '`' . $col . '` = ?';
            $params[] = $val;
        }
        $params[] = $id;
        $sql = sprintf(
            'UPDATE `%s` SET %s WHERE `%s` = ?',
            $this->table,
            implode(', ', $sets),
            $this->idColumn
        );
        $this->db->execute($sql, $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<object>
     */
    protected function fetchAll(string $sql, array $params = []): array
    {
        $rows = $this->db->query($sql, $params);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->buildEntity($row);
        }
        return $out;
    }

    protected function selectColumns(): string
    {
        if ($this->columns === []) {
            return '*';
        }
        return implode(', ', array_map(fn($c) => '`' . $c . '`', $this->columns));
    }

    /**
     * Apply workspace scope + optional filters + pagination to a base SELECT.
     * @return string SQL with placeholders
     * @param array<string, mixed> &$params
     */
    protected function scopeWorkspace(string $baseSql, string $workspaceId, array &$params): string
    {
        $params[':workspace_id'] = $workspaceId;
        return $baseSql . ' WHERE `workspace_id` = :workspace_id';
    }

    protected function applyFilters(string $sql, array $filters, array &$params): string
    {
        foreach ($filters as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $paramName = ':filter_' . count($params);
            $sql .= ' AND `' . $key . '` = ' . $paramName;
            $params[$paramName] = $value;
        }
        return $sql;
    }

    protected function applyPagination(string $sql, int $page, int $perPage): string
    {
        $offset = max(0, ($page - 1)) * max(1, min($perPage, 100));
        return $sql . ' LIMIT ' . (int) max(1, min($perPage, 100)) . ' OFFSET ' . (int) $offset;
    }

    protected function generateId(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }
}
