<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\DTOs;

class ResearchData
{
    public function __construct(
        public string $relatedType,
        public string $relatedId,
        public string $source,
        public ?string $referenceUrl = null,
        public ?\DateTimeImmutable $dateResearched = null,
        public ?string $evidence = null,
        public string $verificationStatus = 'researched',
        public ?int $confidenceLevel = null,
        public ?string $reviewerId = null,
        public ?\DateTimeImmutable $nextVerificationDate = null,
        public ?string $createdBy = null,
    ) {}

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            $raw['related_type'] ?? 'lead',
            $raw['related_id'] ?? '',
            $raw['source'] ?? '',
            $raw['reference_url'] ?? null,
            isset($raw['date_researched']) && $raw['date_researched'] !== ''
                ? new \DateTimeImmutable($raw['date_researched'])
                : null,
            $raw['evidence'] ?? null,
            $raw['verification_status'] ?? 'researched',
            $raw['confidence_level'] !== null ? (int) $raw['confidence_level'] : null,
            $raw['reviewer_id'] ?? null,
            isset($raw['next_verification_date']) && $raw['next_verification_date'] !== ''
                ? new \DateTimeImmutable($raw['next_verification_date'])
                : null,
            $raw['created_by'] ?? null,
        );
    }
}
