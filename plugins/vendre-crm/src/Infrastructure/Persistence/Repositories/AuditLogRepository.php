<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\AuditLog;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;

class AuditLogRepository extends BaseRepository implements AuditLogRepositoryInterface
{
    protected string $table = 'audit_logs';
    protected string $entityClass = AuditLog::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'user_id', 'action', 'entity_type', 'entity_id',
        'old_values', 'new_values', 'ip_address', 'created_at',
    ];

    protected function buildEntity(array $row): object
    {
        return new AuditLog(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['user_id'] ?? null,
            $row['action'],
            $row['entity_type'],
            $row['entity_id'],
            $row['old_values'] !== null && is_string($row['old_values']) ? json_decode($row['old_values'], true) : null,
            $row['new_values'] !== null && is_string($row['new_values']) ? json_decode($row['new_values'], true) : null,
            $row['ip_address'] ?? null,
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var AuditLog $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'user_id' => $entity->userId,
            'action' => $entity->action,
            'entity_type' => $entity->entityType,
            'entity_id' => $entity->entityId,
            'old_values' => $entity->oldValues !== null ? json_encode($entity->oldValues) : null,
            'new_values' => $entity->newValues !== null ? json_encode($entity->newValues) : null,
            'ip_address' => $entity->ipAddress,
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

    public function log(
        string $workspaceId,
        string $userId,
        string $action,
        string $entityType,
        string $entityId,
        ?array $oldValues,
        ?array $newValues,
        ?string $ipAddress
    ): void {
        $id = $this->generateId();
        $sql = 'INSERT INTO `' . $this->table . '` (`id`, `workspace_id`, `user_id`, `action`, `entity_type`, `entity_id`, `old_values`, `new_values`, `ip_address`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
        $this->db->execute($sql, [
            $id, $workspaceId, $userId, $action, $entityType, $entityId,
            $oldValues !== null ? json_encode($oldValues) : null,
            $newValues !== null ? json_encode($newValues) : null,
            $ipAddress,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }
}
