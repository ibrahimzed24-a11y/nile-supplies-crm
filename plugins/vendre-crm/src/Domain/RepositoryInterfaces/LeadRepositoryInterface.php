<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\Lead;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<Lead>
 */
interface LeadRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function countByWorkspace(string $workspaceId, array $filters = []): int;

    public function findByStatus(string $workspaceId, string $status, int $page = 1, int $perPage = 25): array;

    public function search(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array;

    public function findByOwner(string $workspaceId, string $ownerId, int $page = 1, int $perPage = 25): array;

    /** True when $userId is a member of $workspaceId and the workspace is active. */
    public function isActiveMember(string $workspaceId, string $userId): bool;
}
