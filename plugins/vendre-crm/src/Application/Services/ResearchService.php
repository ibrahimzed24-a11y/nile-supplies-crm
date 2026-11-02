<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Application\DTOs\ResearchData;
use Vendre\Crm\Domain\Entities\ResearchRecord;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\ResearchRecordRepositoryInterface;

class ResearchService
{
    public function __construct(
        private ResearchRecordRepositoryInterface $researchRepo,
        private AuditLogRepositoryInterface $auditRepo,
    ) {}

    /**
     * @return list<ResearchRecord>
     */
    public function listResearch(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        return $this->researchRepo->findByWorkspace($workspaceId, $filters, $page, $perPage);
    }

    public function countResearch(string $workspaceId, array $filters = []): int
    {
        return $this->researchRepo->countByWorkspace($workspaceId, $filters);
    }

    public function findByRelated(string $workspaceId, string $relatedType, string $relatedId): array
    {
        return $this->researchRepo->findByRelated($workspaceId, $relatedType, $relatedId);
    }

    public function findByVerificationStatus(string $workspaceId, string $status): array
    {
        return $this->researchRepo->findByVerificationStatus($workspaceId, $status);
    }

    public function findDueForVerification(string $workspaceId): array
    {
        return $this->researchRepo->findDueForVerification($workspaceId);
    }

    public function getResearch(string $workspaceId, string $id): ?ResearchRecord
    {
        $r = $this->researchRepo->findInWorkspace($workspaceId, $id);
        if ($r === null || $r->workspaceId !== $workspaceId) {
            return null;
        }
        return $r;
    }

    public function createResearch(string $workspaceId, array $raw, ?string $userId = null, ?string $ip = null): ResearchRecord
    {
        $data = ResearchData::fromArray($raw);
        $this->validateResearch($data);

        $entity = new ResearchRecord(
            null,
            $workspaceId,
            $data->relatedType,
            $data->relatedId,
            $data->source,
            $data->referenceUrl,
            $data->dateResearched,
            $data->evidence,
            $data->verificationStatus,
            $data->confidenceLevel,
            $data->reviewerId,
            $data->nextVerificationDate,
            $data->createdBy ?? $userId,
            new \DateTimeImmutable(),
        );

        $id = $this->researchRepo->save($entity);
        $entity = $this->researchRepo->findInWorkspace($workspaceId, $id);
        if ($entity === null) {
            throw new \RuntimeException('Failed to persist research record.');
        }

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'create', 'research_record', $id, null, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function updateResearch(string $workspaceId, string $id, array $raw, ?string $userId = null, ?string $ip = null): ResearchRecord
    {
        $existing = $this->getResearch($workspaceId, $id);
        if ($existing === null) {
            throw new \DomainException('Research record not found or not accessible.');
        }

        $old = $this->entityToArray($existing);
        $data = ResearchData::fromArray($raw);
        $this->validateResearch($data);

        $entity = new ResearchRecord(
            $id,
            $workspaceId,
            $data->relatedType,
            $data->relatedId,
            $data->source,
            $data->referenceUrl,
            $data->dateResearched,
            $data->evidence,
            $data->verificationStatus,
            $data->confidenceLevel,
            $data->reviewerId,
            $data->nextVerificationDate,
            $existing->createdBy,
            $existing->createdAt,
            new \DateTimeImmutable(),
        );

        $this->researchRepo->save($entity);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'research_record', $id, $old, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function deleteResearch(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): bool
    {
        $existing = $this->getResearch($workspaceId, $id);
        if ($existing === null) {
            return false;
        }
        $result = $this->researchRepo->deleteInWorkspace($workspaceId, $id);
        if ($result) {
            $this->auditRepo->log($workspaceId, $userId ?? 'system', 'delete', 'research_record', $id, $this->entityToArray($existing), null, $ip);
        }
        return $result;
    }

    private function validateResearch(ResearchData $data): void
    {
        if (trim($data->source) === '') {
            throw new \InvalidArgumentException('Research source is required.');
        }
        $allowed = ['researched', 'partially_verified', 'verified'];
        if (!in_array($data->verificationStatus, $allowed, true)) {
            throw new \InvalidArgumentException('Invalid verification status.');
        }
        if ($data->confidenceLevel !== null && ($data->confidenceLevel < 0 || $data->confidenceLevel > 100)) {
            throw new \InvalidArgumentException('Confidence level must be between 0 and 100.');
        }
        if ($data->referenceUrl !== null && filter_var($data->referenceUrl, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('Invalid reference URL.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function entityToArray(ResearchRecord $r): array
    {
        return [
            'id' => $r->id,
            'related_type' => $r->relatedType,
            'related_id' => $r->relatedId,
            'source' => $r->source,
            'reference_url' => $r->referenceUrl,
            'date_researched' => $r->dateResearched?->format('Y-m-d'),
            'evidence' => $r->evidence,
            'verification_status' => $r->verificationStatus,
            'confidence_level' => $r->confidenceLevel,
            'reviewer_id' => $r->reviewerId,
            'next_verification_date' => $r->nextVerificationDate?->format('Y-m-d'),
        ];
    }
}
