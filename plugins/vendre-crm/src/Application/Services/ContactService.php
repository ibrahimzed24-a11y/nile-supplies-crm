<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Application\DTOs\ContactData;
use Vendre\Crm\Domain\Entities\Contact;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\ContactRepositoryInterface;

/**
 * Business logic for contacts. Scoped to the current workspace.
 *
 * @param array<string, mixed> $raw
 */
class ContactService
{
    public function __construct(
        private ContactRepositoryInterface $contactRepo,
        private AuditLogRepositoryInterface $auditRepo,
    ) {}

    /**
     * @return list<Contact>
     */
    public function listContacts(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        return $this->contactRepo->findByWorkspace($workspaceId, $filters, $page, $perPage);
    }

    public function countContacts(string $workspaceId, array $filters = []): int
    {
        return $this->contactRepo->countByWorkspace($workspaceId, $filters);
    }

    public function searchContacts(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array
    {
        return $this->contactRepo->search($workspaceId, $term, $page, $perPage);
    }

    public function getContact(string $workspaceId, string $id): ?Contact
    {
        $c = $this->contactRepo->findInWorkspace($workspaceId, $id);
        if ($c === null || $c->workspaceId !== $workspaceId) {
            return null;
        }
        return $c;
    }

    public function findContactsByOrganization(string $workspaceId, string $organizationId, int $page = 1, int $perPage = 25): array
    {
        return $this->contactRepo->findByOrganization($workspaceId, $organizationId, $page, $perPage);
    }

    public function createContact(string $workspaceId, array $raw, ?string $userId = null, ?string $ip = null): Contact
    {
        $data = ContactData::fromArray($raw);
        $this->validateContact($data, $workspaceId);

        $entity = new Contact(
            null,
            $workspaceId,
            $data->organizationId,
            $data->firstName,
            $data->lastName,
            $data->jobTitle,
            $data->email,
            $data->phone,
            $data->whatsapp,
            $data->country,
            $data->linkedinUrl,
            $data->notes,
            $data->tags,
            $data->ownerId,
            $data->createdBy ?? $userId,
            $data->updatedBy ?? $userId,
            new \DateTimeImmutable(),
        );

        $id = $this->contactRepo->save($entity);
        $entity = $this->contactRepo->findInWorkspace($workspaceId, $id);
        if ($entity === null) {
            throw new \RuntimeException('Failed to persist contact.');
        }

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'create', 'contact', $id, null, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function updateContact(string $workspaceId, string $id, array $raw, ?string $userId = null, ?string $ip = null): Contact
    {
        $existing = $this->getContact($workspaceId, $id);
        if ($existing === null) {
            throw new \DomainException('Contact not found or not accessible.');
        }

        $old = $this->entityToArray($existing);
        $data = ContactData::fromArray($raw);
        $this->validateContact($data, $workspaceId);

        $entity = new Contact(
            $id,
            $workspaceId,
            $data->organizationId,
            $data->firstName,
            $data->lastName,
            $data->jobTitle,
            $data->email,
            $data->phone,
            $data->whatsapp,
            $data->country,
            $data->linkedinUrl,
            $data->notes,
            $data->tags,
            $data->ownerId,
            $existing->createdBy,
            $data->updatedBy ?? $userId,
            $existing->createdAt,
            new \DateTimeImmutable(),
        );

        $this->contactRepo->save($entity);
        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'contact', $id, $old, $this->entityToArray($entity), $ip);
        return $entity;
    }

    public function deleteContact(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): bool
    {
        $existing = $this->getContact($workspaceId, $id);
        if ($existing === null) {
            return false;
        }
        $result = $this->contactRepo->deleteInWorkspace($workspaceId, $id);
        if ($result) {
            $this->auditRepo->log($workspaceId, $userId ?? 'system', 'delete', 'contact', $id, $this->entityToArray($existing), null, $ip);
        }
        return $result;
    }

    private function validateContact(ContactData $data, string $workspaceId): void
    {
        if (trim($data->firstName) === '' || trim($data->lastName) === '') {
            throw new \InvalidArgumentException('First name and last name are required.');
        }
        if ($data->email !== null && filter_var($data->email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid email.');
        }
        if ($data->linkedinUrl !== null && filter_var($data->linkedinUrl, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('Invalid LinkedIn URL.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function entityToArray(Contact $c): array
    {
        return [
            'id' => $c->id,
            'first_name' => $c->firstName,
            'last_name' => $c->lastName,
            'job_title' => $c->jobTitle,
            'email' => $c->email,
            'phone' => $c->phone,
            'whatsapp' => $c->whatsapp,
            'country' => $c->country,
            'linkedin_url' => $c->linkedinUrl,
            'notes' => $c->notes,
            'tags' => $c->tags,
            'owner_id' => $c->ownerId,
            'organization_id' => $c->organizationId,
        ];
    }
}
