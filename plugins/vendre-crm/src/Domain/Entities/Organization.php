<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Organization entity.
 */
class Organization
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $workspaceId,
        public readonly string $name,
        public readonly ?string $website,
        public readonly ?string $industry,
        public readonly ?string $country,
        public readonly ?string $city,
        public readonly ?string $address,
        public readonly ?string $businessEmail,
        public readonly ?string $phone,
        public readonly ?string $companySize,
        public readonly ?string $leadSource,
        public readonly ?string $notes,
        /** @var list<string> */
        public readonly array $tags,
        public readonly ?string $createdBy,
        public readonly ?string $updatedBy,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}
}
