<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Audit log entry - records who changed what and when.
 */
class AuditLog
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly ?string $userId,
        public readonly string $action, // create, update, delete, convert, import, export
        public readonly string $entityType,
        public readonly string $entityId,
        /** @var array<string, mixed>|null */
        public readonly ?array $oldValues,
        /** @var array<string, mixed>|null */
        public readonly ?array $newValues,
        public readonly ?string $ipAddress,
        public readonly \DateTimeImmutable $createdAt,
    ) {}
}
