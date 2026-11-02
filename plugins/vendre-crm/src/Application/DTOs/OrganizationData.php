<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\DTOs;

/**
 * Input data transfer object for creating/updating an organization.
 *
 * @param array<string, mixed> $raw
 */
class OrganizationData
{
    public function __construct(
        public string $name,
        public ?string $website = null,
        public ?string $industry = null,
        public ?string $country = null,
        public ?string $city = null,
        public ?string $address = null,
        public ?string $businessEmail = null,
        public ?string $phone = null,
        public ?string $companySize = null,
        public ?string $leadSource = null,
        public ?string $notes = null,
        /** @var list<string> */
        public array $tags = [],
        public ?string $createdBy = null,
        public ?string $updatedBy = null,
    ) {}

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            $raw['name'] ?? '',
            $raw['website'] ?? null,
            $raw['industry'] ?? null,
            $raw['country'] ?? null,
            $raw['city'] ?? null,
            $raw['address'] ?? null,
            $raw['business_email'] ?? null,
            $raw['phone'] ?? null,
            $raw['company_size'] ?? null,
            $raw['lead_source'] ?? null,
            $raw['notes'] ?? null,
            is_array($raw['tags'] ?? null) ? $raw['tags'] : [],
            $raw['created_by'] ?? null,
            $raw['updated_by'] ?? null,
        );
    }
}
