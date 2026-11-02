<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Deal entity - a sales opportunity in the pipeline.
 */
class Deal
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly string $pipelineStageId,
        public readonly ?string $organizationId,
        public readonly ?string $contactId,
        public readonly ?string $leadId,
        public readonly string $name,
        public readonly float $value,
        public readonly string $currency,
        public readonly ?\DateTimeImmutable $expectedCloseDate,
        public readonly int $probability, // 0-100
        public readonly ?string $lostReason,
        public readonly ?\DateTimeImmutable $nextFollowUp,
        public readonly ?string $notes,
        public readonly ?string $ownerId,
        public readonly ?string $createdBy,
        public readonly ?string $updatedBy,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}
}
