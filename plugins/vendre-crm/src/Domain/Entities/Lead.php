<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Lead entity.
 *
 * Statuses: new, researching, contacted, qualified, unqualified, converted.
 * After conversion into a deal, lead history is preserved via converted_deal_id.
 */
class Lead
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly ?string $organizationId,
        public readonly ?string $contactId,
        public readonly string $name,
        public readonly ?string $industry,
        public readonly ?string $country,
        public readonly ?string $website,
        public readonly ?string $email,
        public readonly ?string $phone,
        public readonly ?string $leadSource,
        public readonly string $qualificationStatus, // new, researching, contacted, qualified, unqualified, converted
        public readonly ?string $leadPriority,
        public readonly ?int $leadScore, // null unless scoring rules defined
        public readonly ?string $researchNotes,
        public readonly string $verificationStatus, // unverified, partially_verified, verified
        /** @var list<string> */
        public readonly array $evidenceReferences,
        public readonly ?string $nextAction,
        public readonly ?string $ownerId,
        public readonly ?string $convertedDealId,
        public readonly ?string $createdBy,
        public readonly ?string $updatedBy,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}

    public function isConverted(): bool
    {
        return $this->qualificationStatus === 'converted';
    }
}
