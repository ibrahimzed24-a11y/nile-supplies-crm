<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\Activity;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<Activity>
 */
interface ActivityRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function countByWorkspace(string $workspaceId, array $filters = []): int;

    public function findByRelated(string $workspaceId, string $relatedType, string $relatedId, int $page = 1, int $perPage = 25): array;

    public function findByOwner(string $workspaceId, string $ownerId, int $page = 1, int $perPage = 25): array;
}
