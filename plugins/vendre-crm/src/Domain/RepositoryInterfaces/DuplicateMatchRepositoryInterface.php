<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\DuplicateMatch;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<DuplicateMatch>
 */
interface DuplicateMatchRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function findPending(string $workspaceId): array;

    public function findByEntity(string $workspaceId, string $entityType, string $entityId): array;
}
