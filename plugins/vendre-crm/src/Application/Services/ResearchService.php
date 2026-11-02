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
        $data = $this->researchData($raw);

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
            $userId,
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
        $data = $this->researchData($raw);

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

    /**
     * Author and workspace come from the caller, never from the input.
     * Dates are strict YYYY-MM-DD, confidence 0-100, the reference URL http(s) only.
     *
     * @param array<string, mixed> $raw
     */
    private function researchData(array $raw): ResearchData
    {
        unset($raw['created_by'], $raw['updated_by'], $raw['workspace_id']);
        foreach (['related_type', 'related_id', 'source', 'reference_url', 'date_researched', 'evidence', 'verification_status', 'confidence_level', 'reviewer_id', 'next_verification_date'] as $key) {
            if (isset($raw[$key]) && !is_string($raw[$key]) && !($key === 'confidence_level' && is_int($raw[$key]))) {
                throw new \InvalidArgumentException('Invalid research input.');
            }
        }
        foreach (['date_researched', 'next_verification_date'] as $key) {
            $date = (string) ($raw[$key] ?? '');
            if ($date !== '' && (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                throw new \InvalidArgumentException('Invalid date.');
            }
        }
        $confidence = (string) ($raw['confidence_level'] ?? '');
        if ($confidence !== '' && preg_match('/^\d{1,3}$/', $confidence) !== 1) {
            throw new \InvalidArgumentException('Confidence level must be between 0 and 100.');
        }
        $raw['confidence_level'] = $confidence === '' ? null : (int) $confidence;
        foreach (['reference_url', 'reviewer_id', 'evidence'] as $key) {
            if (($raw[$key] ?? null) === '') {
                $raw[$key] = null;
            }
        }
        $data = ResearchData::fromArray($raw);
        $this->validateResearch($data);
        return $data;
    }

    private function validateResearch(ResearchData $data): void
    {
        if (!in_array($data->relatedType, ['organization', 'contact', 'lead', 'deal'], true) || $data->relatedId === '') {
            throw new \InvalidArgumentException('Invalid related record.');
        }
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
        $scheme = $data->referenceUrl !== null ? strtolower((string) parse_url($data->referenceUrl, PHP_URL_SCHEME)) : '';
        if ($data->referenceUrl !== null && (filter_var($data->referenceUrl, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true))) {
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
