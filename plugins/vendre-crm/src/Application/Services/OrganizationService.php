<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Application\DTOs\OrganizationData;
use Vendre\Crm\Domain\Entities\Organization;
use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\OrganizationRepositoryInterface;
use Vendre\Crm\Infrastructure\Auth\Session;
use Vendre\Crm\Infrastructure\Auth\Request;

/**
 * Business logic for organizations.
 * All operations are scoped to the current workspace.
 */
class OrganizationService
{
    public function __construct(
        private OrganizationRepositoryInterface $orgRepo,
        private AuditLogRepositoryInterface $auditRepo,
        private Session $session,
    ) {}

    /**
     * @return list<Organization>
     * @param array<string, mixed> $filters
     */
    public function listOrganizations(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        return $this->orgRepo->findByWorkspace($workspaceId, $filters, $page, $perPage);
    }

    public function countOrganizations(string $workspaceId, array $filters = []): int
    {
        return $this->orgRepo->countByWorkspace($workspaceId, $filters);
    }

    public function searchOrganizations(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array
    {
        return $this->orgRepo->search($workspaceId, $term, $page, $perPage);
    }

    public function getOrganization(string $workspaceId, string $id): ?Organization
    {
        $org = $this->orgRepo->findInWorkspace($workspaceId, $id);
        if ($org === null || $org->workspaceId !== $workspaceId) {
            return null;
        }
        return $org;
    }

    /**
     * Create an organization within a workspace.
     * @param array<string, mixed> $raw
     */
    public function createOrganization(string $workspaceId, array $raw, ?string $userId = null, ?string $ip = null): Organization
    {
        $data = OrganizationData::fromArray($raw);
        $this->validateOrganization($data);

        $entity = new Organization(
            null,
            $workspaceId,
            $data->name,
            $data->website,
            $data->industry,
            $data->country,
            $data->city,
            $data->address,
            $data->businessEmail,
            $data->phone,
            $data->companySize,
            $data->leadSource,
            $data->notes,
            $data->tags,
            $data->createdBy ?? $userId,
            $data->updatedBy ?? $userId,
            new \DateTimeImmutable(),
        );

        $id = $this->orgRepo->save($entity);
        $entity = $this->orgRepo->findInWorkspace($workspaceId, $id);
        if ($entity === null) {
            throw new \RuntimeException('Failed to persist organization.');
        }

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'create', 'organization', $id, null, $this->entityToArray($entity), $ip);

        return $entity;
    }

    /**
     * Update an organization. Enforces workspace ownership.
     * @param array<string, mixed> $raw
     */
    public function updateOrganization(string $workspaceId, string $id, array $raw, ?string $userId = null, ?string $ip = null): Organization
    {
        $existing = $this->getOrganization($workspaceId, $id);
        if ($existing === null) {
            throw new \DomainException('Organization not found or not accessible.');
        }

        $old = $this->entityToArray($existing);

        $data = OrganizationData::fromArray($raw);
        $this->validateOrganization($data);

        $entity = new Organization(
            $id,
            $workspaceId,
            $data->name,
            $data->website,
            $data->industry,
            $data->country,
            $data->city,
            $data->address,
            $data->businessEmail,
            $data->phone,
            $data->companySize,
            $data->leadSource,
            $data->notes,
            $data->tags,
            $existing->createdBy,
            $data->updatedBy ?? $userId,
            $existing->createdAt,
            new \DateTimeImmutable(),
        );

        $this->orgRepo->save($entity);

        $this->auditRepo->log($workspaceId, $userId ?? 'system', 'update', 'organization', $id, $old, $this->entityToArray($entity), $ip);

        return $entity;
    }

    public function deleteOrganization(string $workspaceId, string $id, ?string $userId = null, ?string $ip = null): bool
    {
        $existing = $this->getOrganization($workspaceId, $id);
        if ($existing === null) {
            return false;
        }
        $result = $this->orgRepo->deleteInWorkspace($workspaceId, $id);
        if ($result) {
            $this->auditRepo->log($workspaceId, $userId ?? 'system', 'delete', 'organization', $id, $this->entityToArray($existing), null, $ip);
        }
        return $result;
    }

    private function validateOrganization(OrganizationData $data): void
    {
        if (trim($data->name) === '') {
            throw new \InvalidArgumentException('Organization name is required.');
        }
        if ($data->businessEmail !== null && !filter_var($data->businessEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid business email.');
        }
        if ($data->website !== null && !filter_var($data->website, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Invalid website URL.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function entityToArray(Organization $org): array
    {
        return [
            'id' => $org->id,
            'name' => $org->name,
            'website' => $org->website,
            'industry' => $org->industry,
            'country' => $org->country,
            'city' => $org->city,
            'address' => $org->address,
            'business_email' => $org->businessEmail,
            'phone' => $org->phone,
            'company_size' => $org->companySize,
            'lead_source' => $org->leadSource,
            'notes' => $org->notes,
            'tags' => $org->tags,
        ];
    }
}
