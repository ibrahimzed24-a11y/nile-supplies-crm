<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\Contact;
use Vendre\Crm\Domain\RepositoryInterfaces\ContactRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;

class ContactRepository extends BaseRepository implements ContactRepositoryInterface
{
    protected string $table = 'contacts';
    protected string $entityClass = Contact::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'organization_id', 'first_name', 'last_name',
        'job_title', 'email', 'phone', 'whatsapp', 'country', 'linkedin_url',
        'notes', 'tags', 'owner_id', 'created_by', 'updated_by', 'created_at', 'updated_at',
    ];
    /** @var array<string, string> */
    protected array $workspaceReferences = ['organization_id' => 'organizations'];

    protected function buildEntity(array $row): object
    {
        return new Contact(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['organization_id'] ?? null,
            $row['first_name'],
            $row['last_name'],
            $row['job_title'] ?? null,
            $row['email'] ?? null,
            $row['phone'] ?? null,
            $row['whatsapp'] ?? null,
            $row['country'] ?? null,
            $row['linkedin_url'] ?? null,
            $row['notes'] ?? null,
            $row['tags'] !== null && is_string($row['tags']) ? json_decode($row['tags'], true) ?? [] : (array) ($row['tags'] ?? []),
            $row['owner_id'] ?? null,
            $row['created_by'] ?? null,
            $row['updated_by'] ?? null,
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
            $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var Contact $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'organization_id' => $entity->organizationId,
            'first_name' => $entity->firstName,
            'last_name' => $entity->lastName,
            'job_title' => $entity->jobTitle,
            'email' => $entity->email,
            'phone' => $entity->phone,
            'whatsapp' => $entity->whatsapp,
            'country' => $entity->country,
            'linkedin_url' => $entity->linkedinUrl,
            'notes' => $entity->notes,
            'tags' => $entity->tags !== [] ? json_encode($entity->tags) : null,
            'owner_id' => $entity->ownerId,
            'created_by' => $entity->createdBy,
            'updated_by' => $entity->updatedBy,
            'created_at' => $entity->createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $entity->updatedAt?->format('Y-m-d H:i:s'),
        ];
    }

    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $params = [];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql = $this->scopeWorkspace($sql, $workspaceId, $params);
        $sql = $this->applyFilters($sql, $filters, $params);
        $sql .= ' ORDER BY `last_name` ASC, `first_name` ASC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }

    public function countByWorkspace(string $workspaceId, array $filters = []): int
    {
        $params = [];
        $sql = 'SELECT COUNT(*) AS cnt FROM `' . $this->table . '`';
        $sql = $this->scopeWorkspace($sql, $workspaceId, $params);
        $sql = $this->applyFilters($sql, $filters, $params);
        $row = $this->db->queryFirst($sql, $params);
        return (int) ($row['cnt'] ?? 0);
    }

    public function findByOrganization(string $workspaceId, string $organizationId, int $page = 1, int $perPage = 25): array
    {
        $params = [':workspace_id' => $workspaceId, ':organization_id' => $organizationId];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `organization_id` = :organization_id';
        $sql .= ' ORDER BY `last_name` ASC, `first_name` ASC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }

    public function search(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array
    {
        $params = [
            ':workspace_id' => $workspaceId,
            ':term' => '%' . $term . '%',
        ];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND (`first_name` LIKE :term OR `last_name` LIKE :term OR `email` LIKE :term OR `phone` LIKE :term)';
        $sql .= ' ORDER BY `last_name` ASC, `first_name` ASC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }

    public function findByEmail(string $workspaceId, string $email): ?Contact
    {
        $params = [':workspace_id' => $workspaceId, ':email' => $email];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `email` = :email LIMIT 1';
        $row = $this->db->queryFirst($sql, $params);
        return $row === null ? null : $this->buildEntity($row);
    }
}
