<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\Organization;
use Vendre\Crm\Domain\RepositoryInterfaces\OrganizationRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;

/**
 * @param array<string, mixed> $filters
 */
class OrganizationRepository extends BaseRepository implements OrganizationRepositoryInterface
{
    protected string $table = 'organizations';
    protected string $entityClass = Organization::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'name', 'website', 'industry', 'country', 'city',
        'address', 'business_email', 'phone', 'company_size', 'lead_source',
        'notes', 'tags', 'created_by', 'updated_by', 'created_at', 'updated_at',
    ];

    protected function buildEntity(array $row): object
    {
        return new Organization(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['name'],
            $row['website'] ?? null,
            $row['industry'] ?? null,
            $row['country'] ?? null,
            $row['city'] ?? null,
            $row['address'] ?? null,
            $row['business_email'] ?? null,
            $row['phone'] ?? null,
            $row['company_size'] ?? null,
            $row['lead_source'] ?? null,
            $row['notes'] ?? null,
            $row['tags'] !== null && is_string($row['tags']) ? json_decode($row['tags'], true) ?? [] : (array) ($row['tags'] ?? []),
            $row['created_by'] ?? null,
            $row['updated_by'] ?? null,
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
            $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var Organization $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'name' => $entity->name,
            'website' => $entity->website,
            'industry' => $entity->industry,
            'country' => $entity->country,
            'city' => $entity->city,
            'address' => $entity->address,
            'business_email' => $entity->businessEmail,
            'phone' => $entity->phone,
            'company_size' => $entity->companySize,
            'lead_source' => $entity->leadSource,
            'notes' => $entity->notes,
            'tags' => $entity->tags !== [] ? json_encode($entity->tags) : null,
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
        $sql .= ' ORDER BY `name` ASC';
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

    public function search(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array
    {
        $params = [':workspace_id' => $workspaceId, ':term' => '%' . $term . '%'];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND (`name` LIKE :term OR `business_email` LIKE :term OR `industry` LIKE :term)';
        $sql .= ' ORDER BY `name` ASC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }

    public function findByWebsite(string $workspaceId, string $website): ?Organization
    {
        $params = [':workspace_id' => $workspaceId, ':website' => $website];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `website` = :website LIMIT 1';
        $row = $this->db->queryFirst($sql, $params);
        return $row === null ? null : $this->buildEntity($row);
    }

    /**
     * Contacts, leads and deals point at an organization with ON DELETE SET NULL,
     * so the database alone would silently unlink them. Refuse the delete instead
     * while any record still references the organization.
     *
     * @throws DeletionBlockedException with counts per dependent table
     */
    public function deleteInWorkspace(string $workspaceId, string $id): bool
    {
        if ($workspaceId === '' || $id === '' || $this->findInWorkspace($workspaceId, $id) === null) {
            return false;
        }
        $counts = [];
        foreach (['contacts', 'leads', 'deals'] as $table) {
            $row = $this->db->queryFirst(sprintf('SELECT COUNT(*) AS n FROM `%s` WHERE `organization_id` = ?', $table), [$id]);
            $n = (int) ($row['n'] ?? 0);
            if ($n > 0) {
                $counts[$table] = $n;
            }
        }
        if ($counts !== []) {
            throw new DeletionBlockedException('This organization still has linked records.', $counts);
        }
        return parent::deleteInWorkspace($workspaceId, $id);
    }
}
