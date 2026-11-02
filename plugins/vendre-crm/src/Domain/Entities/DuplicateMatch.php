<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Duplicate match entity - possible duplicates for manual review.
 */
class DuplicateMatch
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly string $entityType,
        public readonly string $entityId,
        public readonly string $matchedType,
        public readonly string $matchedId,
        public readonly string $matchField,
        public readonly string $matchValue,
        public readonly string $status, // pending, reviewed, dismissed, merged
        public readonly ?string $reviewedBy,
        public readonly ?\DateTimeImmutable $reviewedAt,
        public readonly \DateTimeImmutable $createdAt,
    ) {}
}
