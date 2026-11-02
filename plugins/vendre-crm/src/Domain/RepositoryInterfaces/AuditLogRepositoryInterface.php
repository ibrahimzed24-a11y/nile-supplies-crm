<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\AuditLog;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<AuditLog>
 */
interface AuditLogRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function log(
        string $workspaceId,
        string $userId,
        string $action,
        string $entityType,
        string $entityId,
        ?array $oldValues,
        ?array $newValues,
        ?string $ipAddress
    ): void;
}
