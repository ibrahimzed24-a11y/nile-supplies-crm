<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Workspace entity. Every CRM record belongs to exactly one workspace.
 * Data isolation is enforced at the repository layer using workspace_id.
 */
class Workspace
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $code,
        public readonly bool $isActive,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}
}
