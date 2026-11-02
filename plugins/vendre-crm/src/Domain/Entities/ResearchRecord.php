<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Research record - tracks research sources and verification status.
 *
 * Never fabricates research results; all fields come from user input.
 */
class ResearchRecord
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly string $relatedType,
        public readonly string $relatedId,
        public readonly string $source,
        public readonly ?string $referenceUrl,
        public readonly ?\DateTimeImmutable $dateResearched,
        public readonly ?string $evidence,
        public readonly string $verificationStatus, // researched, partially_verified, verified
        public readonly ?int $confidenceLevel, // 0-100 where justified
        public readonly ?string $reviewerId,
        public readonly ?\DateTimeImmutable $nextVerificationDate,
        public readonly ?string $createdBy,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}
}
