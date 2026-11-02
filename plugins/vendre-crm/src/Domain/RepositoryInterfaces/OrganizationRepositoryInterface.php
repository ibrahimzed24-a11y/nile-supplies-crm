<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\Organization;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<Organization>
 */
interface OrganizationRepositoryInterface extends CrudRepositoryInterface
{
    /**
     * @param string $workspaceId
     * @param array<string, mixed> $filters
     * @param int $page
     * @param int $perPage
     * @return list<Organization>
     */
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function countByWorkspace(string $workspaceId, array $filters = []): int;

    public function search(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array;

    public function findByWebsite(string $workspaceId, string $website): ?Organization;
}
