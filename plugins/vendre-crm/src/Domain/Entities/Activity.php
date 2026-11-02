<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Activity entity - calls, meetings, follow-ups, logged emails, notes, other.
 */
class Activity
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly string $activityType, // call, meeting, followup, email, note, other
        public readonly string $relatedType, // lead, contact, deal, organization
        public readonly string $relatedId,
        public readonly \DateTimeImmutable $dateTime,
        public readonly ?string $outcome,
        public readonly ?string $notes,
        public readonly ?string $ownerId,
        public readonly ?string $createdBy,
        public readonly \DateTimeImmutable $createdAt,
    ) {}
}
