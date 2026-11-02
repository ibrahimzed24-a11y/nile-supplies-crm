<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Application\DTOs\LeadData;
use Vendre\Crm\Domain\Entities\Lead;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DealRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\LeadRepositoryInterface;

/**
 * Business logic for leads, including conversion into deals.
 *
 * Lead statuses: new, researching, contacted, qualified, unqualified, converted.
 * Conversion preserves lead history via converted_deal_id.
 *
 * @param array<string, mixed> $raw
 */
class LeadService
{
    public function __construct(
        private LeadRepositoryInterface $leadRepo,
        private DealRepositoryInterface $dealRepo,
        private AuditLogRepositoryInterface $auditRepo,
    ) {}

    /**
     * @return list<Lead>
     */
    public function listLeads(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        return $this->leadRepo->findByWorkspace($workspaceId, $filters, $page, $perPage);
    }

    public function countLeads(string $workspaceId, array $filters = []): int
    {
        return $this->leadRepo->countByWorkspace($workspaceId, $filters);
    }

    public function countLeadsByStatus(string $workspaceId): array
    {
        $statuses = ['new', 'researching', 'contacted', 'qualified', 'unqualified', 'converted'];
        $out = [];
        foreach ($statuses as $status) {
            $out[$status] = $this->leadRepo->countByWorkspace($workspaceId, ['qualification_status' => $status]);
        }
        return $out;
    }

    public function searchLeads(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array
    {
        return $this->leadRepo->search($workspaceId, $term, $page, $perPage);
    }

    public function getLead(string $workspaceId, string $id): ?Lead
    {
        $lead = $this->leadRepo->findInWorkspace($workspaceId, $id);
        if ($lead === null || $lead->workspaceId !== $workspaceId) {
            return null;
        }
        return $lead;
    }

    /**
     * Owner and author come from the server: the lead is owned and created by
     * $userId (the authenticated user). owner_id, created_by and updated_by in
     * $raw are ignored, so a request cannot assign a lead to someone else.
     * Linked organization and contact are checked by the repository: they must
     * be in $workspaceId and fit together.
     */
    public function createLead(string $workspaceId, array $raw, ?string $userId = null, ?string $ip = null): Lead
    {
        $data = LeadData::fromArray($raw);
        $this->validateLead($data);

        $entity = new Lead(
            null,
            $workspaceId,
            $data->organizationId,
            $data->contactId,
            $data->name,
            $data->industry,
            $data->country,
            $data->website,
            $data->email,
            $data->phone,
            $data->leadSource,
            $data->qualificationStatus,
            $data->leadPriority,
            $data->leadScore,
            $data->researchNotes,
            $data->verificationStatus,
            $data->evidenceReferences,
            $data->nextAction,
            $userId, // owner: the acting user; owner_id in the input is ignored
            null, // converted_deal_id
            $userId,
            $userId,
            new \DateTimeImmutable(),
        );

        $id = $this->leadRepo->save($entity);
        $entity = $this->leadRepo->findInWorkspace($workspaceId, $id);
        if ($entity === null) {
            throw new \RuntimeException('Failed to persist lead.');
        }

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'create', 'lead', $id, null, $this->entityToArray($entity), $ip);
        return $entity;
    }

    /** Keeps the existing owner and author; owner_id, created_by and updated_by in $raw are ignored. */
    public function updateLead(string $workspaceId, string $id, array $raw, ?string $userId = null, ?string $ip = null): Lead
    {
        $existing = $this->getLead($workspaceId, $id);
        if ($existing === null) {
            throw new \DomainException('Lead not found or not accessible.');
        }

        $old = $this->entityToArray($existing);
        $data = LeadData::fromArray($raw);
        $this->validateLead($data);

        $entity = new Lead(
            $id,
            $workspaceId,
            $data->organizationId,
            $data->contactId,
            $data->name,
            $data->industry,
            $data->country,
            $data->website,
            $data->email,
            $data->phone,
            $data->leadSource,
            $data->qualificationStatus,
            $data->leadPriority,
            $data->leadScore,
            $data->researchNotes,
            $data->verificationStatus,
            $data->evidenceReferences,
            $data->nextAction,
            $existing->ownerId, // owner is not changed through the input
            $existing->convertedDealId,
            $existing->createdBy,
            $userId,
            $existing->createdAt,
            new \DateTimeImmutable(),
        );

        $this->leadRepo->save($entity);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'lead', $id, $old, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function deleteLead(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): bool
    {
        $existing = $this->getLead($workspaceId, $id);
        if ($existing === null) {
            return false;
        }
        if ($existing->isConverted() && $existing->convertedDealId !== null) {
            throw new \DomainException('Cannot delete a converted lead. Deactivate instead.');
        }
        $result = $this->leadRepo->deleteInWorkspace($workspaceId, $id);
        if ($result) {
            $this->auditRepo->log($workspaceId, $userId ?? 'system', 'delete', 'lead', $id, $this->entityToArray($existing), null, $ip);
        }
        return $result;
    }

    /**
     * Convert a qualified lead into a deal.
     * Preserves lead history: lead remains with qualification_status='converted'
     * and converted_deal_id pointing to the new deal.
     */
    public function convertToDeal(
        string $workspaceId,
        string $leadId,
        array $dealData,
        ?string $userId = null,
        ?string $ip = null
    ): array {
        $lead = $this->getLead($workspaceId, $leadId);
        if ($lead === null) {
            throw new \DomainException('Lead not found or not accessible.');
        }
        if ($lead->isConverted()) {
            throw new \DomainException('Lead is already converted.');
        }

        $oldLead = $this->entityToArray($lead);

        // Mark the lead as converted (history preserved).
        $convertedLead = new Lead(
            $lead->id,
            $lead->workspaceId,
            $lead->organizationId,
            $lead->contactId,
            $lead->name,
            $lead->industry,
            $lead->country,
            $lead->website,
            $lead->email,
            $lead->phone,
            $lead->leadSource,
            'converted',
            $lead->leadPriority,
            $lead->leadScore,
            $lead->researchNotes,
            $lead->verificationStatus,
            $lead->evidenceReferences,
            $lead->nextAction,
            $lead->ownerId,
            null, // converted_deal_id filled below
            $lead->createdBy,
            $userId,
            $lead->createdAt,
            new \DateTimeImmutable(),
        );
        $this->leadRepo->save($convertedLead);

        // Create the deal.
        $deal = new \Vendre\Crm\Domain\Entities\Deal(
            null,
            $workspaceId,
            $dealData['pipeline_stage_id'] ?? '',
            $lead->organizationId,
            $lead->contactId,
            $lead->id,
            $dealData['name'] ?? $lead->name,
            (float) ($dealData['value'] ?? 0.0),
            $dealData['currency'] ?? 'USD',
            isset($dealData['expected_close_date']) && $dealData['expected_close_date'] !== ''
                ? new \DateTimeImmutable($dealData['expected_close_date'])
                : null,
            (int) ($dealData['probability'] ?? 0),
            $dealData['lost_reason'] ?? null,
            isset($dealData['next_follow_up']) && $dealData['next_follow_up'] !== ''
                ? new \DateTimeImmutable($dealData['next_follow_up'])
                : null,
            $dealData['notes'] ?? null,
            $dealData['owner_id'] ?? $lead->ownerId,
            $userId,
            $userId,
            new \DateTimeImmutable(),
        );

        $dealId = $this->dealRepo->save($deal);

        // Update lead to reference the deal.
        $leadWithDeal = new Lead(
            $lead->id,
            $lead->workspaceId,
            $lead->organizationId,
            $lead->contactId,
            $lead->name,
            $lead->industry,
            $lead->country,
            $lead->website,
            $lead->email,
            $lead->phone,
            $lead->leadSource,
            'converted',
            $lead->leadPriority,
            $lead->leadScore,
            $lead->researchNotes,
            $lead->verificationStatus,
            $lead->evidenceReferences,
            $lead->nextAction,
            $lead->ownerId,
            $dealId,
            $lead->createdBy,
            $userId,
            $lead->createdAt,
            new \DateTimeImmutable(),
        );
        $this->leadRepo->save($leadWithDeal);

        $newDeal = $this->dealRepo->findInWorkspace($workspaceId, $dealId);
        if ($newDeal === null) {
            throw new \RuntimeException('Failed to create deal from lead.');
        }

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'convert', 'lead', $lead->id, $oldLead, ['converted_deal_id' => $dealId], $ip);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'create', 'deal', $dealId, null, $this->dealToArray($newDeal), $ip);

        return ['lead' => $leadWithDeal, 'deal' => $newDeal];
    }

    /**
     * @return array<string, mixed>
     */
    private function entityToArray(Lead $l): array
    {
        return [
            'id' => $l->id,
            'name' => $l->name,
            'organization_id' => $l->organizationId,
            'contact_id' => $l->contactId,
            'industry' => $l->industry,
            'country' => $l->country,
            'website' => $l->website,
            'email' => $l->email,
            'phone' => $l->phone,
            'lead_source' => $l->leadSource,
            'qualification_status' => $l->qualificationStatus,
            'lead_priority' => $l->leadPriority,
            'lead_score' => $l->leadScore,
            'research_notes' => $l->researchNotes,
            'verification_status' => $l->verificationStatus,
            'evidence_references' => $l->evidenceReferences,
            'next_action' => $l->nextAction,
            'owner_id' => $l->ownerId,
            'converted_deal_id' => $l->convertedDealId,
        ];
    }

    private function dealToArray(\Vendre\Crm\Domain\Entities\Deal $d): array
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
            'probability' => $d->probability,
            'owner_id' => $d->ownerId,
        ];
    }

    private function validateLead(LeadData $data): void
    {
        if (trim($data->name) === '') {
            throw new \InvalidArgumentException('Lead name is required.');
        }
        $allowed = ['new', 'researching', 'contacted', 'qualified', 'unqualified', 'converted'];
        if (!in_array($data->qualificationStatus, $allowed, true)) {
            throw new \InvalidArgumentException('Invalid qualification status.');
        }
        $allowedVerif = ['unverified', 'partially_verified', 'verified'];
        if (!in_array($data->verificationStatus, $allowedVerif, true)) {
            throw new \InvalidArgumentException('Invalid verification status.');
        }
        if ($data->email !== null && filter_var($data->email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid email.');
        }
        if ($data->website !== null && filter_var($data->website, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('Invalid website URL.');
        }
    }
}
