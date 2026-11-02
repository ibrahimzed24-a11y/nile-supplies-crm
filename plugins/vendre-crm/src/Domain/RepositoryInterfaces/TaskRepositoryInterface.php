<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\Task;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<Task>
 */
interface TaskRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function countByWorkspace(string $workspaceId, array $filters = []): int;

    public function findDueToday(string $workspaceId): array;

    public function findOverdue(string $workspaceId): array;

    public function findUpcoming(string $workspaceId, \DateTimeImmutable $from, \DateTimeImmutable $to): array;

    public function findCompleted(string $workspaceId, int $page = 1, int $perPage = 25): array;

    public function findByOwner(string $workspaceId, string $ownerId, int $page = 1, int $perPage = 25): array;
}
