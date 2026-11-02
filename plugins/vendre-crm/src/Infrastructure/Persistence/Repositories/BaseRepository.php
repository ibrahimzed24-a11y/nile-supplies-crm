<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\Database;

/**
 * Base PDO repository.
 *
 * Subclasses define $table, $entityClass, and $columns. Workspace isolation
 * is enforced here, in the data-access layer: on a workspace-scoped table
 * every read, update and delete by id also matches workspace_id, linked ids
 * must belong to the same workspace, and the unscoped findById()/delete()
 * refuse to run.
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
    /** False only for global tables without a workspace_id column (users). */
    protected bool $workspaceScoped = true;
    /**
     * Foreign key columns that must point at a row of the same workspace.
     * @var array<string, string> column => referenced table
     */
    protected array $workspaceReferences = [];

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

    /**
     * Unscoped lookup by id, for global tables only. A workspace-scoped
     * repository refuses it: use findInWorkspace().
     */
    public function findById(string $id): ?object
    {
        $this->assertUnscopedAllowed('findById');
        $sql = sprintf(
            'SELECT %s FROM `%s` WHERE `%s` = ? LIMIT 1',
            $this->selectColumns(),
            $this->table,
            $this->idColumn
        );
        $row = $this->db->queryFirst($sql, [$id]);
        return $row === null ? null : $this->buildEntity($row);
    }

    /**
     * Find a record by id only if it belongs to $workspaceId.
     */
    public function findInWorkspace(string $workspaceId, string $id): ?object
    {
        $this->assertScoped();
        if ($workspaceId === '' || $id === '') {
            return null;
        }
        $sql = sprintf(
            'SELECT %s FROM `%s` WHERE `%s` = ? AND `workspace_id` = ? LIMIT 1',
            $this->selectColumns(),
            $this->table,
            $this->idColumn
        );
        $row = $this->db->queryFirst($sql, [$id, $workspaceId]);
        return $row === null ? null : $this->buildEntity($row);
    }

    public function save(object $entity): string
    {
        $id = $entity->id ?? null;
        if (!$this->workspaceScoped) {
            if ($id !== null && $this->exists($id)) {
                $this->update($entity, $id);
                return $id;
            }
            $id ??= $this->generateId();
            $this->insert($entity, $id);
            return $id;
        }

        $values = $this->entityToValues($entity);
        $workspaceId = (string) ($values['workspace_id'] ?? '');
        if ($workspaceId === '') {
            throw new CrossWorkspaceAccessException('A workspace is required to save this record.');
        }
        $this->assertReferencesInWorkspace($values, $workspaceId);

        if ($id !== null) {
            $owner = $this->workspaceOf($id);
            if ($owner !== null) {
                if ($owner !== $workspaceId) {
                    throw new CrossWorkspaceAccessException();
                }
                $this->update($entity, $id);
                return $id;
            }
        } else {
            $id = $this->generateId();
        }
        $this->insert($entity, $id);
        return $id;
    }

    /**
     * Unscoped delete, for global tables only. A workspace-scoped repository
     * refuses it: use deleteInWorkspace().
     */
    public function delete(string $id): bool
    {
        $this->assertUnscopedAllowed('delete');
        $sql = sprintf('DELETE FROM `%s` WHERE `%s` = ?', $this->table, $this->idColumn);
        return $this->db->execute($sql, [$id]) > 0;
    }

    /**
     * Delete a record only if it belongs to $workspaceId.
     */
    public function deleteInWorkspace(string $workspaceId, string $id): bool
    {
        $this->assertScoped();
        if ($workspaceId === '' || $id === '') {
            return false;
        }
        $sql = sprintf('DELETE FROM `%s` WHERE `%s` = ? AND `workspace_id` = ?', $this->table, $this->idColumn);
        return $this->db->execute($sql, [$id, $workspaceId]) > 0;
    }

    protected function exists(string $id): bool
    {
        $sql = sprintf('SELECT 1 FROM `%s` WHERE `%s` = ? LIMIT 1', $this->table, $this->idColumn);
        return $this->db->queryFirst($sql, [$id]) !== null;
    }

    /**
     * Workspace that owns $id, or null when the id does not exist.
     */
    protected function workspaceOf(string $id): ?string
    {
        $sql = sprintf('SELECT `workspace_id` FROM `%s` WHERE `%s` = ? LIMIT 1', $this->table, $this->idColumn);
        $row = $this->db->queryFirst($sql, [$id]);
        return $row === null ? null : (string) $row['workspace_id'];
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function assertReferencesInWorkspace(array $values, string $workspaceId): void
    {
        foreach ($this->workspaceReferences as $column => $table) {
            $ref = $values[$column] ?? null;
            if ($ref === null || $ref === '') {
                continue;
            }
            $sql = sprintf('SELECT 1 FROM `%s` WHERE `id` = ? AND `workspace_id` = ? LIMIT 1', $table);
            if ($this->db->queryFirst($sql, [(string) $ref, $workspaceId]) === null) {
                throw new CrossWorkspaceAccessException('A linked record does not belong to this workspace.');
            }
        }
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
        $where = sprintf('`%s` = ?', $this->idColumn);
        if ($this->workspaceScoped) {
            $where .= ' AND `workspace_id` = ?';
            $params[] = (string) ($values['workspace_id'] ?? '');
        }
        $sql = sprintf(
            'UPDATE `%s` SET %s WHERE %s',
            $this->table,
            implode(', ', $sets),
            $where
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

    private function assertScoped(): void
    {
        if (!$this->workspaceScoped) {
            throw new \LogicException(sprintf('Table %s is not workspace-scoped.', $this->table));
        }
    }

    private function assertUnscopedAllowed(string $method): void
    {
        if ($this->workspaceScoped) {
            throw new \LogicException(sprintf('%s::%s() is unscoped; use the workspace-scoped method.', static::class, $method));
        }
    }
}
