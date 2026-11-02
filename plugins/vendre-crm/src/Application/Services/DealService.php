<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Application\DTOs\DealData;
use Vendre\Crm\Domain\Entities\Deal;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DealRepositoryInterface;

/**
 * Business logic for deals and the sales pipeline.
 *
 * @param array<string, mixed> $raw
 */
class DealService
{
    public function __construct(
        private DealRepositoryInterface $dealRepo,
        private AuditLogRepositoryInterface $auditRepo,
    ) {}

    /**
     * @return list<Deal>
     */
    public function listDeals(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        return $this->dealRepo->findByWorkspace($workspaceId, $filters, $page, $perPage);
    }

    public function countDeals(string $workspaceId, array $filters = []): int
    {
        return $this->dealRepo->countByWorkspace($workspaceId, $filters);
    }

    public function pipelineValue(string $workspaceId): float
    {
        return $this->dealRepo->pipelineValue($workspaceId);
    }

    public function getDeal(string $workspaceId, string $id): ?Deal
    {
        $deal = $this->dealRepo->findInWorkspace($workspaceId, $id);
        if ($deal === null || $deal->workspaceId !== $workspaceId) {
            return null;
        }
        return $deal;
    }

    public function findDealsByStage(string $workspaceId, string $stageId, int $page = 1, int $perPage = 25): array
    {
        return $this->dealRepo->findByStage($workspaceId, $stageId, $page, $perPage);
    }

    public function createDeal(string $workspaceId, array $raw, ?string $userId = null, ?string $ip = null): Deal
    {
        $data = DealData::fromArray($raw);
        $this->validateDeal($data);

        $entity = new Deal(
            null,
            $workspaceId,
            $data->pipelineStageId,
            $data->organizationId,
            $data->contactId,
            $data->leadId,
            $data->name,
            $data->value,
            $data->currency,
            $data->expectedCloseDate,
            $data->probability,
            $data->lostReason,
            $data->nextFollowUp,
            $data->notes,
            $data->ownerId,
            $data->createdBy ?? $userId,
            $data->updatedBy ?? $userId,
            new \DateTimeImmutable(),
        );

        $id = $this->dealRepo->save($entity);
        $entity = $this->dealRepo->findInWorkspace($workspaceId, $id);
        if ($entity === null) {
            throw new \RuntimeException('Failed to persist deal.');
        }

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'create', 'deal', $id, null, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function updateDeal(string $workspaceId, string $id, array $raw, ?string $userId = null, ?string $ip = null): Deal
    {
        $existing = $this->getDeal($workspaceId, $id);
        if ($existing === null) {
            throw new \DomainException('Deal not found or not accessible.');
        }

        $old = $this->entityToArray($existing);
        $data = DealData::fromArray($raw);
        $this->validateDeal($data);

        $entity = new Deal(
            $id,
            $workspaceId,
            $data->pipelineStageId,
            $data->organizationId,
            $data->contactId,
            $data->leadId,
            $data->name,
            $data->value,
            $data->currency,
            $data->expectedCloseDate,
            $data->probability,
            $data->lostReason,
            $data->nextFollowUp,
            $data->notes,
            $data->ownerId,
            $existing->createdBy,
            $data->updatedBy ?? $userId,
            $existing->createdAt,
            new \DateTimeImmutable(),
        );

        $this->dealRepo->save($entity);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'deal', $id, $old, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function deleteDeal(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): bool
    {
        $existing = $this->getDeal($workspaceId, $id);
        if ($existing === null) {
            return false;
        }
        $result = $this->dealRepo->deleteInWorkspace($workspaceId, $id);
        if ($result) {
            $this->auditRepo->log($workspaceId, $userId ?? 'system', 'delete', 'deal', $id, $this->entityToArray($existing), null, $ip);
        }
        return $result;
    }

    public function moveDealToStage(string $workspaceId, string $dealId, string $stageId, ?string $userId = null, ?string $ip = null): Deal
    {
        $deal = $this->getDeal($workspaceId, $dealId);
        if ($deal === null) {
            throw new \DomainException('Deal not found or not accessible.');
        }
        $old = $this->entityToArray($deal);

        $entity = new Deal(
            $deal->id,
            $deal->workspaceId,
            $stageId,
            $deal->organizationId,
            $deal->contactId,
            $deal->leadId,
            $deal->name,
            $deal->value,
            $deal->currency,
            $deal->expectedCloseDate,
            $deal->probability,
            $deal->lostReason,
            $deal->nextFollowUp,
            $deal->notes,
            $deal->ownerId,
            $deal->createdBy,
            $userId,
            $deal->createdAt,
            new \DateTimeImmutable(),
        );
        $this->dealRepo->save($entity);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'deal', $dealId, $old, $this->entityToArray($entity), $ip);
        return $entity;
    }

    private function validateDeal(DealData $data): void
    {
        if (trim($data->name) === '') {
            throw new \InvalidArgumentException('Deal name is required.');
        }
        if ($data->pipelineStageId === '') {
            throw new \InvalidArgumentException('Pipeline stage is required.');
        }
        if ($data->probability < 0 || $data->probability > 100) {
            throw new \InvalidArgumentException('Probability must be between 0 and 100.');
        }
        if ($data->value < 0) {
            throw new \InvalidArgumentException('Deal value must be non-negative.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function entityToArray(Deal $d): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'value' => $d->value,
            'currency' => $d->currency,
            'pipeline_stage_id' => $d->pipelineStageId,
            'organization_id' => $d->organizationId,
            'contact_id' => $d->contactId,
            'lead_id' => $d->leadId,
            'expected_close_date' => $d->expectedCloseDate?->format('Y-m-d'),
            'probability' => $d->probability,
            'lost_reason' => $d->lostReason,
            'next_follow_up' => $d->nextFollowUp?->format('Y-m-d H:i:s'),
            'notes' => $d->notes,
            'owner_id' => $d->ownerId,
        ];
    }
}
