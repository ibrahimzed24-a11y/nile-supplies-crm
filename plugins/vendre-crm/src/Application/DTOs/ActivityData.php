<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\DTOs;

class ActivityData
{
    public function __construct(
        public string $activityType,
        public string $relatedType,
        public string $relatedId,
        public \DateTimeImmutable $dateTime,
        public ?string $outcome = null,
        public ?string $notes = null,
        public ?string $ownerId = null,
        public ?string $createdBy = null,
    ) {}

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            $raw['activity_type'] ?? 'call',
            $raw['related_type'] ?? 'lead',
            $raw['related_id'] ?? '',
            isset($raw['date_time']) && $raw['date_time'] !== ''
                ? new \DateTimeImmutable($raw['date_time'])
                : new \DateTimeImmutable(),
            $raw['outcome'] ?? null,
            $raw['notes'] ?? null,
            $raw['owner_id'] ?? null,
            $raw['created_by'] ?? null,
        );
    }
}
