<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Task / follow-up entity.
 *
 * Statuses: pending, in_progress, completed, cancelled.
 * Priorities: low, medium, high, urgent.
 */
class Task
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly string $title,
        public readonly ?string $description,
        public readonly ?\DateTimeImmutable $dueDate,
        public readonly string $priority,
        public readonly string $status,
        public readonly string $relatedType,
        public readonly string $relatedId,
        public readonly ?string $ownerId,
        public readonly ?\DateTimeImmutable $completedAt,
        public readonly ?string $createdBy,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}

    public function isOverdue(): bool
    {
        if ($this->status === 'completed') {
            return false;
        }
        if ($this->dueDate === null) {
            return false;
        }
        return $this->dueDate < new \DateTimeImmutable('today');
    }

    public function isDueToday(): bool
    {
        if ($this->dueDate === null) {
            return false;
        }
        return $this->dueDate->format('Y-m-d') === (new \DateTimeImmutable('today'))->format('Y-m-d');
    }
}
