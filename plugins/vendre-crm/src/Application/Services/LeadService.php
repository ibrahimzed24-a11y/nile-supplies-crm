<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Application\DTOs\LeadData;
use Vendre\Crm\Domain\Entities\Deal;
use Vendre\Crm\Domain\Entities\Lead;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DealRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\LeadRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;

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
        private Database $db,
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
     * Convert a lead into a deal, as ONE atomic operation. Enforced here, not only in a form handler:
     * - $userId is the authenticated user: an active member of $workspaceId whose role
     *   may convert (owner, admin, manager, sales; never view_only). Otherwise nothing is written.
     * - Everything runs in one database transaction (Database::transactional, which is
     *   START TRANSACTION / COMMIT / ROLLBACK on the WordPress adapter too). The lead is
     *   claimed with one conditional UPDATE, so of two repeated or concurrent requests only
     *   one converts; the other is refused. Any failure after that rolls back the claim,
     *   the deal and the audit rows: a deal never exists next to an unconverted lead.
     * - The deal's created_by and updated_by are $userId. owner_id, created_by,
     *   updated_by and workspace_id in $dealData are ignored.
     * - Owner rule: the deal keeps the lead's owner while that owner is still an
     *   active member of the workspace; otherwise the acting user owns it.
     * - The pipeline stage is required. Stage, organization, contact and lead must
     *   be in $workspaceId and agree with each other (checked by the repositories
     *   inside the transaction); a mismatch is refused, never rewritten.
     *
     * @param array<string, mixed> $dealData
     * @return array{lead: Lead, deal: Deal}
     */
    public function convertToDeal(
        string $workspaceId,
        string $leadId,
        array $dealData,
        ?string $userId = null,
        ?string $ip = null
    ): array {
        ActorPolicy::authorize($this->leadRepo->memberRole(...), $workspaceId, $userId, 'convert');
        $userId = (string) $userId;

        return $this->db->transactional(function () use ($workspaceId, $leadId, $dealData, $userId, $ip): array {
            $lead = $this->getLead($workspaceId, $leadId);
            if ($lead === null) {
                throw new \DomainException('Lead not found or not accessible.');
            }
            if ($lead->isConverted()) {
                throw new \DomainException('Lead is already converted.');
            }

            $oldLead = $this->entityToArray($lead);

            $stageId = self::text($dealData, 'pipeline_stage_id');
            if ($stageId === null) {
                throw new \InvalidArgumentException('Pipeline stage is required.');
            }
            $value = (float) (is_numeric($dealData['value'] ?? null) ? $dealData['value'] : 0);
            $probability = (int) (is_numeric($dealData['probability'] ?? null) ? $dealData['probability'] : 0);
            if ($value < 0) {
                throw new \InvalidArgumentException('Deal value must be non-negative.');
            }
            if ($probability < 0 || $probability > 100) {
                throw new \InvalidArgumentException('Probability must be between 0 and 100.');
            }
            $closeDate = self::text($dealData, 'expected_close_date');
            $followUp = self::text($dealData, 'next_follow_up');

            $ownerId = $lead->ownerId !== null && $lead->ownerId !== '' && $this->leadRepo->isActiveMember($workspaceId, $lead->ownerId)
                ? $lead->ownerId
                : $userId;

            // Claim first: a repeated or concurrent conversion matches no row and stops here.
            if (!$this->leadRepo->claimForConversion($workspaceId, $leadId, $userId)) {
                throw new \DomainException('Lead is already converted.');
            }

            $deal = new Deal(
                null,
                $workspaceId,
                $stageId,
                $lead->organizationId,
                $lead->contactId,
                $leadId,
                self::text($dealData, 'name') ?? $lead->name,
                $value,
                self::text($dealData, 'currency') ?? 'USD',
                $closeDate !== null ? new \DateTimeImmutable($closeDate) : null,
                $probability,
                self::text($dealData, 'lost_reason'),
                $followUp !== null ? new \DateTimeImmutable($followUp) : null,
                self::text($dealData, 'notes'),
                $ownerId, // owner rule above; owner_id in $dealData is ignored
                $userId,
                $userId,
                new \DateTimeImmutable(),
            );
            // A refused deal (foreign stage, mismatched contact) throws here and the claim is rolled back.
            $dealId = $this->dealRepo->save($deal);
            $this->leadRepo->linkConvertedDeal($workspaceId, $leadId, $dealId);

            $newDeal = $this->dealRepo->findInWorkspace($workspaceId, $dealId);
            $newLead = $this->leadRepo->findInWorkspace($workspaceId, $leadId);
            if ($newDeal === null || $newLead === null) {
                throw new \RuntimeException('Failed to create deal from lead.');
            }

            $this->auditRepo->log($workspaceId, $userId, 'convert', 'lead', $leadId, $oldLead, ['converted_deal_id' => $dealId], $ip);
            $this->auditRepo->log($workspaceId, $userId, 'create', 'deal', $dealId, null, $this->dealToArray($newDeal), $ip);

            return ['lead' => $newLead, 'deal' => $newDeal];
        });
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

    /** @param array<string, mixed> $data */
    private static function text(array $data, string $key): ?string
    {
        $v = $data[$key] ?? null;
        if (!is_string($v)) {
            return null;
        }
        $v = trim($v);
        return $v === '' ? null : $v;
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
