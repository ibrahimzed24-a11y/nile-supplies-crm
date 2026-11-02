<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Contact entity. Multiple contacts per organization.
 */
class Contact
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly ?string $organizationId,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly ?string $jobTitle,
        public readonly ?string $email,
        public readonly ?string $phone,
        public readonly ?string $whatsapp,
        public readonly ?string $country,
        public readonly ?string $linkedinUrl,
        public readonly ?string $notes,
        /** @var list<string> */
        public readonly array $tags,
        public readonly ?string $ownerId,
        public readonly ?string $createdBy,
        public readonly ?string $updatedBy,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}

    public function fullName(): string
    {
        return trim($this->firstName . ' ' . $this->lastName);
    }
}
