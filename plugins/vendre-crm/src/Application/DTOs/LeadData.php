<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\DTOs;

class LeadData
{
    public function __construct(
        public string $name,
        public ?string $organizationId = null,
        public ?string $contactId = null,
        public ?string $industry = null,
        public ?string $country = null,
        public ?string $website = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $leadSource = null,
        public string $qualificationStatus = 'new',
        public ?string $leadPriority = null,
        public ?int $leadScore = null,
        public ?string $researchNotes = null,
        public string $verificationStatus = 'unverified',
        /** @var list<string> */
        public array $evidenceReferences = [],
        public ?string $nextAction = null,
        public ?string $ownerId = null,
        public ?string $createdBy = null,
        public ?string $updatedBy = null,
    ) {}

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            $raw['name'] ?? '',
            $raw['organization_id'] ?? null,
            $raw['contact_id'] ?? null,
            $raw['industry'] ?? null,
            $raw['country'] ?? null,
            $raw['website'] ?? null,
            $raw['email'] ?? null,
            $raw['phone'] ?? null,
            $raw['lead_source'] ?? null,
            $raw['qualification_status'] ?? 'new',
            $raw['lead_priority'] ?? null,
            isset($raw['lead_score']) ? (int) $raw['lead_score'] : null,
            $raw['research_notes'] ?? null,
            $raw['verification_status'] ?? 'unverified',
            is_array($raw['evidence_references'] ?? null) ? $raw['evidence_references'] : [],
            $raw['next_action'] ?? null,
            $raw['owner_id'] ?? null,
            $raw['created_by'] ?? null,
            $raw['updated_by'] ?? null,
        );
    }
}
