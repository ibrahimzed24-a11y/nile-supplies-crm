<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\Task;
use Vendre\Crm\Domain\RepositoryInterfaces\TaskRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;

class TaskRepository extends BaseRepository implements TaskRepositoryInterface
{
    protected string $table = 'tasks';
    protected string $entityClass = Task::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'title', 'description', 'due_date', 'priority',
        'status', 'related_type', 'related_id', 'owner_id', 'completed_at',
        'created_by', 'created_at', 'updated_at',
    ];

    protected function buildEntity(array $row): object
    {
        return new Task(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['title'],
            $row['description'] ?? null,
            $row['due_date'] ? new \DateTimeImmutable($row['due_date']) : null,
            $row['priority'],
            $row['status'],
            $row['related_type'],
            $row['related_id'],
            $row['owner_id'] ?? null,
            $row['completed_at'] ? new \DateTimeImmutable($row['completed_at']) : null,
            $row['created_by'] ?? null,
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
            $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var Task $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'title' => $entity->title,
            'description' => $entity->description,
            'due_date' => $entity->dueDate?->format('Y-m-d'),
            'priority' => $entity->priority,
            'status' => $entity->status,
            'related_type' => $entity->relatedType,
            'related_id' => $entity->relatedId,
            'owner_id' => $entity->ownerId,
            'completed_at' => $entity->completedAt?->format('Y-m-d H:i:s'),
            'created_by' => $entity->createdBy,
            'created_at' => $entity->createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $entity->updatedAt?->format('Y-m-d H:i:s'),
        ];
    }

    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $params = [];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql = $this->scopeWorkspace($sql, $workspaceId, $params);
        $sql = $this->applyFilters($sql, $filters, $params);
        $sql .= ' ORDER BY `due_date` ASC NULLS LAST, `created_at` DESC';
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

    public function findDueToday(string $workspaceId): array
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $params = [':workspace_id' => $workspaceId, ':due_date' => $today];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `due_date` = :due_date AND `status` != \'completed\'';
        $sql .= ' ORDER BY `priority` DESC, `title` ASC';
        return $this->fetchAll($sql, $params);
    }

    public function findOverdue(string $workspaceId): array
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $params = [':workspace_id' => $workspaceId, ':today' => $today];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `due_date` < :today AND `status` != \'completed\'';
        $sql .= ' ORDER BY `due_date` ASC';
        return $this->fetchAll($sql, $params);
    }

    public function findUpcoming(string $workspaceId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $params = [
            ':workspace_id' => $workspaceId,
            ':from' => $from->format('Y-m-d'),
            ':to' => $to->format('Y-m-d'),
        ];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `due_date` BETWEEN :from AND :to AND `status` != \'completed\'';
        $sql .= ' ORDER BY `due_date` ASC';
        return $this->fetchAll($sql, $params);
    }

    public function findCompleted(string $workspaceId, int $page = 1, int $perPage = 25): array
    {
        return $this->findByWorkspace($workspaceId, ['status' => 'completed'], $page, $perPage);
    }

    public function findByOwner(string $workspaceId, string $ownerId, int $page = 1, int $perPage = 25): array
    {
        $params = [':workspace_id' => $workspaceId, ':owner_id' => $ownerId];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `owner_id` = :owner_id';
        $sql .= ' ORDER BY `due_date` ASC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }
}
