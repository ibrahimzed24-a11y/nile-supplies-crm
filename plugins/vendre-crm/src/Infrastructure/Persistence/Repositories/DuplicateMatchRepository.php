<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\DuplicateMatch;
use Vendre\Crm\Domain\RepositoryInterfaces\DuplicateMatchRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;

class DuplicateMatchRepository extends BaseRepository implements DuplicateMatchRepositoryInterface
{
    protected string $table = 'duplicate_matches';
    protected string $entityClass = DuplicateMatch::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'entity_type', 'entity_id', 'matched_type',
        'matched_id', 'match_field', 'match_value', 'status', 'reviewed_by',
        'reviewed_at', 'created_at',
    ];

    protected function buildEntity(array $row): object
    {
        return new DuplicateMatch(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['entity_type'],
            $row['entity_id'],
            $row['matched_type'],
            $row['matched_id'],
            $row['match_field'],
            $row['match_value'],
            $row['status'],
            $row['reviewed_by'] ?? null,
            $row['reviewed_at'] ? new \DateTimeImmutable($row['reviewed_at']) : null,
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var DuplicateMatch $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'entity_type' => $entity->entityType,
            'entity_id' => $entity->entityId,
            'matched_type' => $entity->matchedType,
            'matched_id' => $entity->matchedId,
            'match_field' => $entity->matchField,
            'match_value' => $entity->matchValue,
            'status' => $entity->status,
            'reviewed_by' => $entity->reviewedBy,
            'reviewed_at' => $entity->reviewedAt?->format('Y-m-d H:i:s'),
            'created_at' => $entity->createdAt->format('Y-m-d H:i:s'),
        ];
    }

    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $params = [];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql = $this->scopeWorkspace($sql, $workspaceId, $params);
        $sql = $this->applyFilters($sql, $filters, $params);
        $sql .= ' ORDER BY `created_at` DESC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }

    public function countByWorkspace(string $workspaceId, array $filters = []): int
    {
        $params = [];
        $sql = 'SELECT COUNT(*) AS cnt FROM `' . $this->table . '`';
        $sql = $this->scopeWorkspace($sql, $workspaceId, $params);
        $sql = $this->applyFilters($sql, $filters, $params);
        $row = $this->db->queryFirst($sql, $params);
        return (int) ($row['cnt'] ?? 0);
    }

    public function findPending(string $workspaceId): array
    {
        return $this->findByWorkspace($workspaceId, ['status' => 'pending']);
    }

    public function findByEntity(string $workspaceId, string $entityType, string $entityId): array
    {
        $params = [':workspace_id' => $workspaceId, ':entity_type' => $entityType, ':entity_id' => $entityId];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `entity_type` = :entity_type AND `entity_id` = :entity_id';
        $sql .= ' ORDER BY `created_at` DESC';
        return $this->fetchAll($sql, $params);
    }
}
