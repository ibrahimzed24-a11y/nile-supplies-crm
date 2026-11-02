<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\Lead;
use Vendre\Crm\Domain\RepositoryInterfaces\LeadRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;

class LeadRepository extends BaseRepository implements LeadRepositoryInterface
{
    protected string $table = 'leads';
    protected string $entityClass = Lead::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'organization_id', 'contact_id', 'name', 'industry',
        'country', 'website', 'email', 'phone', 'lead_source', 'qualification_status',
        'lead_priority', 'lead_score', 'research_notes', 'verification_status',
        'evidence_references', 'next_action', 'owner_id', 'converted_deal_id',
        'created_by', 'updated_by', 'created_at', 'updated_at',
    ];
    /** @var array<string, string> */
    protected array $workspaceReferences = ['organization_id' => 'organizations', 'contact_id' => 'contacts', 'converted_deal_id' => 'deals'];

    /**
     * Linked records must be in the lead's workspace (parent check). When both an
     * organization and a contact are set, the contact must belong to that
     * organization; a contact with no organization may go with any organization
     * of the same workspace.
     *
     * @param array<string, mixed> $values
     */
    protected function assertReferencesInWorkspace(array $values, string $workspaceId): void
    {
        parent::assertReferencesInWorkspace($values, $workspaceId);
        $orgId = (string) ($values['organization_id'] ?? '');
        $contactId = (string) ($values['contact_id'] ?? '');
        if ($orgId === '' || $contactId === '') {
            return;
        }
        $row = $this->db->queryFirst(
            'SELECT `organization_id` FROM `contacts` WHERE `id` = ? AND `workspace_id` = ? LIMIT 1',
            [$contactId, $workspaceId]
        );
        $contactOrg = (string) ($row['organization_id'] ?? '');
        if ($contactOrg !== '' && $contactOrg !== $orgId) {
            throw new InvalidRelationshipException('The contact does not belong to the selected organization.');
        }
    }

    protected function buildEntity(array $row): object
    {
        return new Lead(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['organization_id'] ?? null,
            $row['contact_id'] ?? null,
            $row['name'],
            $row['industry'] ?? null,
            $row['country'] ?? null,
            $row['website'] ?? null,
            $row['email'] ?? null,
            $row['phone'] ?? null,
            $row['lead_source'] ?? null,
            $row['qualification_status'],
            $row['lead_priority'] ?? null,
            $row['lead_score'] !== null ? (int) $row['lead_score'] : null,
            $row['research_notes'] ?? null,
            $row['verification_status'],
            $row['evidence_references'] !== null && is_string($row['evidence_references'])
                ? json_decode($row['evidence_references'], true) ?? []
                : (array) ($row['evidence_references'] ?? []),
            $row['next_action'] ?? null,
            $row['owner_id'] ?? null,
            $row['converted_deal_id'] ?? null,
            $row['created_by'] ?? null,
            $row['updated_by'] ?? null,
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
            $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var Lead $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'organization_id' => $entity->organizationId,
            'contact_id' => $entity->contactId,
            'name' => $entity->name,
            'industry' => $entity->industry,
            'country' => $entity->country,
            'website' => $entity->website,
            'email' => $entity->email,
            'phone' => $entity->phone,
            'lead_source' => $entity->leadSource,
            'qualification_status' => $entity->qualificationStatus,
            'lead_priority' => $entity->leadPriority,
            'lead_score' => $entity->leadScore,
            'research_notes' => $entity->researchNotes,
            'verification_status' => $entity->verificationStatus,
            'evidence_references' => $entity->evidenceReferences !== []
                ? json_encode($entity->evidenceReferences)
                : null,
            'next_action' => $entity->nextAction,
            'owner_id' => $entity->ownerId,
            'converted_deal_id' => $entity->convertedDealId,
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
        $sql .= ' ORDER BY `created_at` DESC';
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

    public function findByStatus(string $workspaceId, string $status, int $page = 1, int $perPage = 25): array
    {
        return $this->findByWorkspace($workspaceId, ['qualification_status' => $status], $page, $perPage);
    }

    public function search(string $workspaceId, string $term, int $page = 1, int $perPage = 25): array
    {
        $params = [
            ':workspace_id' => $workspaceId,
            ':term' => '%' . $term . '%',
        ];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND (`name` LIKE :term OR `email` LIKE :term OR `phone` LIKE :term OR `industry` LIKE :term)';
        $sql .= ' ORDER BY `created_at` DESC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }

    public function findByOwner(string $workspaceId, string $ownerId, int $page = 1, int $perPage = 25): array
    {
        $params = [':workspace_id' => $workspaceId, ':owner_id' => $ownerId];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `owner_id` = :owner_id';
        $sql .= ' ORDER BY `created_at` DESC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }

    public function isActiveMember(string $workspaceId, string $userId): bool
    {
        if ($workspaceId === '' || $userId === '') {
            return false;
        }
        return $this->db->queryFirst(
            'SELECT 1 FROM `workspace_members` wm JOIN `workspaces` w ON w.`id` = wm.`workspace_id` WHERE wm.`workspace_id` = ? AND wm.`user_id` = ? AND w.`is_active` = 1 LIMIT 1',
            [$workspaceId, $userId]
        ) !== null;
    }

    public function memberRole(string $workspaceId, string $userId): ?string
    {
        if ($workspaceId === '' || $userId === '') {
            return null;
        }
        $row = $this->db->queryFirst(
            'SELECT wm.role AS role FROM workspace_members wm JOIN workspaces w ON w.id = wm.workspace_id WHERE wm.workspace_id = ? AND wm.user_id = ? AND w.is_active = 1 LIMIT 1',
            [$workspaceId, $userId]
        );
        return $row === null ? null : (string) $row['role'];
    }

    public function claimForConversion(string $workspaceId, string $leadId, string $userId): bool
    {
        // One conditional UPDATE: of two repeated or concurrent conversions only one matches the row.
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        return $this->db->execute(
            "UPDATE leads SET qualification_status = 'converted', updated_by = ?, updated_at = ? WHERE id = ? AND workspace_id = ? AND converted_deal_id IS NULL AND qualification_status <> 'converted'",
            [$userId, $now, $leadId, $workspaceId]
        ) === 1;
    }

    public function linkConvertedDeal(string $workspaceId, string $leadId, string $dealId): void
    {
        $n = $this->db->execute(
            'UPDATE leads SET converted_deal_id = ? WHERE id = ? AND workspace_id = ?',
            [$dealId, $leadId, $workspaceId]
        );
        if ($n !== 1) {
            throw new \RuntimeException('Failed to link the deal to the lead.');
        }
    }
}
