<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\DTOs;

class ContactData
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public ?string $organizationId = null,
        public ?string $jobTitle = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $whatsapp = null,
        public ?string $country = null,
        public ?string $linkedinUrl = null,
        public ?string $notes = null,
        /** @var list<string> */
        public array $tags = [],
        public ?string $ownerId = null,
        public ?string $createdBy = null,
        public ?string $updatedBy = null,
    ) {}

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            $raw['first_name'] ?? '',
            $raw['last_name'] ?? '',
            $raw['organization_id'] ?? null,
            $raw['job_title'] ?? null,
            $raw['email'] ?? null,
            $raw['phone'] ?? null,
            $raw['whatsapp'] ?? null,
            $raw['country'] ?? null,
            $raw['linkedin_url'] ?? null,
            $raw['notes'] ?? null,
            is_array($raw['tags'] ?? null) ? $raw['tags'] : [],
            $raw['owner_id'] ?? null,
            $raw['created_by'] ?? null,
            $raw['updated_by'] ?? null,
        );
    }
}
