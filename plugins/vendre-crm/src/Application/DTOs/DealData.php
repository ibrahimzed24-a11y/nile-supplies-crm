<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\DTOs;

class DealData
{
    public function __construct(
        public string $pipelineStageId,
        public string $name,
        public float $value = 0.0,
        public string $currency = 'USD',
        public ?\DateTimeImmutable $expectedCloseDate = null,
        public int $probability = 0,
        public ?string $organizationId = null,
        public ?string $contactId = null,
        public ?string $leadId = null,
        public ?string $lostReason = null,
        public ?\DateTimeImmutable $nextFollowUp = null,
        public ?string $notes = null,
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
            $raw['pipeline_stage_id'] ?? '',
            $raw['name'] ?? '',
            (float) ($raw['value'] ?? 0.0),
            $raw['currency'] ?? 'USD',
            isset($raw['expected_close_date']) && $raw['expected_close_date'] !== ''
                ? new \DateTimeImmutable($raw['expected_close_date'])
                : null,
            (int) ($raw['probability'] ?? 0),
            $raw['organization_id'] ?? null,
            $raw['contact_id'] ?? null,
            $raw['lead_id'] ?? null,
            $raw['lost_reason'] ?? null,
            isset($raw['next_follow_up']) && $raw['next_follow_up'] !== ''
                ? new \DateTimeImmutable($raw['next_follow_up'])
                : null,
            $raw['notes'] ?? null,
            $raw['owner_id'] ?? null,
            $raw['created_by'] ?? null,
            $raw['updated_by'] ?? null,
        );
    }
}
