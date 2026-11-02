<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\DTOs;

class TaskData
{
    public function __construct(
        public string $title,
        public ?string $description = null,
        public ?\DateTimeImmutable $dueDate = null,
        public string $priority = 'medium',
        public string $status = 'pending',
        public string $relatedType = 'task',
        public string $relatedId = '',
        public ?string $ownerId = null,
        public ?string $createdBy = null,
    ) {}

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            $raw['title'] ?? '',
            $raw['description'] ?? null,
            isset($raw['due_date']) && $raw['due_date'] !== ''
                ? new \DateTimeImmutable($raw['due_date'])
                : null,
            $raw['priority'] ?? 'medium',
            $raw['status'] ?? 'pending',
            $raw['related_type'] ?? 'task',
            $raw['related_id'] ?? '',
            $raw['owner_id'] ?? null,
            $raw['created_by'] ?? null,
        );
    }
}
