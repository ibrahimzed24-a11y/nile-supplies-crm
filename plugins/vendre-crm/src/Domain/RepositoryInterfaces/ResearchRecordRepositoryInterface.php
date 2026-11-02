<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\ResearchRecord;

/**
 * @template-implements \Vendre\Crm\Domain\RepositoryInterfaces\CrudRepositoryInterface<ResearchRecord>
 */
interface ResearchRecordRepositoryInterface extends CrudRepositoryInterface
{
    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array;

    public function findByRelated(string $workspaceId, string $relatedType, string $relatedId): array;

    public function findByVerificationStatus(string $workspaceId, string $status): array;

    public function findDueForVerification(string $workspaceId): array;
}
