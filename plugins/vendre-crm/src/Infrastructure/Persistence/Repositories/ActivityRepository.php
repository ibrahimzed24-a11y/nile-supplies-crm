<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\Activity;
use Vendre\Crm\Domain\RepositoryInterfaces\ActivityRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;

class ActivityRepository extends BaseRepository implements ActivityRepositoryInterface
{
    protected string $table = 'activities';
    protected string $entityClass = Activity::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'activity_type', 'related_type', 'related_id',
        'date_time', 'outcome', 'notes', 'owner_id', 'created_by', 'created_at',
    ];

    /** related_type => table. Any other type is refused. */
    public const RELATED_TABLES = [
        'organization' => 'organizations',
        'contact' => 'contacts',
        'lead' => 'leads',
        'deal' => 'deals',
    ];

    /**
     * An activity points at one record through related_type/related_id.
     * That record must exist in the same workspace, whoever calls save().
     *
     * @param array<string, mixed> $values
     */
    protected function assertReferencesInWorkspace(array $values, string $workspaceId): void
    {
        parent::assertReferencesInWorkspace($values, $workspaceId);
        $table = self::RELATED_TABLES[(string) ($values['related_type'] ?? '')] ?? null;
        if ($table === null) {
            throw new InvalidRelationshipException('Unknown related record type.');
        }
        $relatedId = (string) ($values['related_id'] ?? '');
        $sql = sprintf('SELECT 1 FROM `%s` WHERE `id` = ? AND `workspace_id` = ? LIMIT 1', $table);
        if ($relatedId === '' || $this->db->queryFirst($sql, [$relatedId, $workspaceId]) === null) {
            throw new CrossWorkspaceAccessException('A linked record does not belong to this workspace.');
        }
    }

    protected function buildEntity(array $row): object
    {
        return new Activity(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['activity_type'],
            $row['related_type'],
            $row['related_id'],
            $row['date_time'] ? new \DateTimeImmutable($row['date_time']) : new \DateTimeImmutable(),
            $row['outcome'] ?? null,
            $row['notes'] ?? null,
            $row['owner_id'] ?? null,
            $row['created_by'] ?? null,
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var Activity $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'activity_type' => $entity->activityType,
            'related_type' => $entity->relatedType,
            'related_id' => $entity->relatedId,
            'date_time' => $entity->dateTime->format('Y-m-d H:i:s'),
            'outcome' => $entity->outcome,
            'notes' => $entity->notes,
            'owner_id' => $entity->ownerId,
            'created_by' => $entity->createdBy,
            'created_at' => $entity->createdAt->format('Y-m-d H:i:s'),
        ];
    }

    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $params = [];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql = $this->scopeWorkspace($sql, $workspaceId, $params);
        $sql = $this->applyFilters($sql, $filters, $params);
        $sql .= ' ORDER BY `date_time` DESC';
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

    public function findByRelated(string $workspaceId, string $relatedType, string $relatedId, int $page = 1, int $perPage = 25): array
    {
        $params = [':workspace_id' => $workspaceId, ':related_type' => $relatedType, ':related_id' => $relatedId];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `related_type` = :related_type AND `related_id` = :related_id';
        $sql .= ' ORDER BY `date_time` DESC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }

    public function findByOwner(string $workspaceId, string $ownerId, int $page = 1, int $perPage = 25): array
    {
        $params = [':workspace_id' => $workspaceId, ':owner_id' => $ownerId];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `owner_id` = :owner_id';
        $sql .= ' ORDER BY `date_time` DESC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }
}
