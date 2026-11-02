<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\Deal;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<Deal>
 */
interface DealRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function countByWorkspace(string $workspaceId, array $filters = []): int;

    public function findByStage(string $workspaceId, string $stageId, int $page = 1, int $perPage = 25): array;

    public function findByOwner(string $workspaceId, string $ownerId, int $page = 1, int $perPage = 25): array;

    public function pipelineValue(string $workspaceId): float;

    public function countWonDeals(string $workspaceId): int;

    public function countLostDeals(string $workspaceId): int;

    /** Role of the user in the workspace, null when not a member of an active workspace. */
    public function memberRole(string $workspaceId, string $userId): ?string;

    /** Owner of the lead in the workspace, null when none or the lead is not found. */
    public function leadOwnerId(string $workspaceId, string $leadId): ?string;
}
