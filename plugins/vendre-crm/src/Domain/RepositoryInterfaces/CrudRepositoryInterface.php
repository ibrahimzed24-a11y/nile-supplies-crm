<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

/**
 * Generic CRUD contract. Every entity repository implements this.
 */
interface CrudRepositoryInterface
{
    public function findById(string $id): ?object;
    public function save(object $entity): string;
    public function delete(string $id): bool;
    public function findInWorkspace(string $workspaceId, string $id): ?object;
    public function deleteInWorkspace(string $workspaceId, string $id): bool;
}
