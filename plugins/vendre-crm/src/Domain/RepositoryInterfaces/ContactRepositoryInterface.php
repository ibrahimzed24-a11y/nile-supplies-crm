<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\Contact;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<Contact>
 */
interface ContactRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function countByWorkspace(string $workspaceId, array $filters = []): int;

    public function findByOrganization(string $workspaceId, string $organizationId, int $page = 1, int $perPage = 25): array;

    public function search(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array;

    public function findByEmail(string $workspaceId, string $email): ?Contact;
}
