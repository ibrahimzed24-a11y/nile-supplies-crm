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

    /** Role of the user in the workspace, null when not a member of an active workspace. */
    public function memberRole(string $workspaceId, string $userId): ?string;

    /** Marks the lead converted only if it is not converted yet; false when someone else already did. */
    public function claimForConversion(string $workspaceId, string $leadId, string $userId): bool;

    /** Links the deal created from the lead; throws when the lead row is not updated. */
    public function linkConvertedDeal(string $workspaceId, string $leadId, string $dealId): void;
}
