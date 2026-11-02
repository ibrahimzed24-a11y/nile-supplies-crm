<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Pipeline stage - configurable per workspace.
 */
class PipelineStage
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly string $name,
        public readonly string $slug,
        public readonly int $sortOrder,
        public readonly ?string $color,
        public readonly bool $isDefault,
        public readonly bool $isClosedWon,
        public readonly bool $isClosedLost,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}
}
