<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Note entity - free-form notes attached to a related record.
 */
class Note
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly string $relatedType,
        public readonly string $relatedId,
        public readonly string $content,
        public readonly ?string $ownerId,
        public readonly ?string $createdBy,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}
}
