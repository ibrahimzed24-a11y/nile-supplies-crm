<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Workspace membership - links a user to a workspace with a role.
 */
class WorkspaceMember
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly string $userId,
        public readonly string $role, // admin, manager, sales, view_only
        public readonly \DateTimeImmutable $createdAt,
    ) {}
}
