<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\Deal;
use Vendre\Crm\Domain\RepositoryInterfaces\DealRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;

class DealRepository extends BaseRepository implements DealRepositoryInterface
{
    protected string $table = 'deals';
    protected string $entityClass = Deal::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'pipeline_stage_id', 'organization_id', 'contact_id',
        'lead_id', 'name', 'value', 'currency', 'expected_close_date', 'probability',
        'lost_reason', 'next_follow_up', 'notes', 'owner_id', 'created_by',
        'updated_by', 'created_at', 'updated_at',
    ];
    /** @var array<string, string> */
    protected array $workspaceReferences = ['pipeline_stage_id' => 'pipeline_stages', 'organization_id' => 'organizations', 'contact_id' => 'contacts', 'lead_id' => 'leads'];

    /**
     * A stage is required, linked records must be in the deal's workspace (parent
     * check), and when both an organization and a contact are set the contact must
     * belong to that organization (same rule as leads).
     *
     * @param array<string, mixed> $values
     */
    protected function assertReferencesInWorkspace(array $values, string $workspaceId): void
    {
        if ((string) ($values['pipeline_stage_id'] ?? '') === '') {
            throw new InvalidRelationshipException('A deal needs a pipeline stage.');
        }
        parent::assertReferencesInWorkspace($values, $workspaceId);
        $orgId = (string) ($values['organization_id'] ?? '');
        $contactId = (string) ($values['contact_id'] ?? '');
        // The deal and the lead it comes from must agree on organization and contact when both are set.
        $leadId = (string) ($values['lead_id'] ?? '');
        if ($leadId !== '') {
            $lead = $this->db->queryFirst(
                'SELECT organization_id, contact_id FROM leads WHERE id = ? AND workspace_id = ? LIMIT 1',
                [$leadId, $workspaceId]
            );
            if ($lead === null) {
                throw new \Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException('The lead does not belong to this workspace.');
            }
            $leadOrg = (string) ($lead['organization_id'] ?? '');
            if ($leadOrg !== '' && $orgId !== '' && $leadOrg !== $orgId) {
                throw new InvalidRelationshipException('The deal organization does not match the lead organization.');
            }
            $leadContact = (string) ($lead['contact_id'] ?? '');
            if ($leadContact !== '' && $contactId !== '' && $leadContact !== $contactId) {
                throw new InvalidRelationshipException('The deal contact does not match the lead contact.');
            }
        }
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
        return new Deal(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['pipeline_stage_id'],
            $row['organization_id'] ?? null,
            $row['contact_id'] ?? null,
            $row['lead_id'] ?? null,
            $row['name'],
            (float) ($row['value'] ?? 0),
            $row['currency'],
            $row['expected_close_date'] ? new \DateTimeImmutable($row['expected_close_date']) : null,
            (int) ($row['probability'] ?? 0),
            $row['lost_reason'] ?? null,
            $row['next_follow_up'] ? new \DateTimeImmutable($row['next_follow_up']) : null,
            $row['notes'] ?? null,
            $row['owner_id'] ?? null,
            $row['created_by'] ?? null,
            $row['updated_by'] ?? null,
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
            $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var Deal $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'pipeline_stage_id' => $entity->pipelineStageId,
            'organization_id' => $entity->organizationId,
            'contact_id' => $entity->contactId,
            'lead_id' => $entity->leadId,
            'name' => $entity->name,
            'value' => $entity->value,
            'currency' => $entity->currency,
            'expected_close_date' => $entity->expectedCloseDate?->format('Y-m-d'),
            'probability' => $entity->probability,
            'lost_reason' => $entity->lostReason,
            'next_follow_up' => $entity->nextFollowUp?->format('Y-m-d H:i:s'),
            'notes' => $entity->notes,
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

    public function findByStage(string $workspaceId, string $stageId, int $page = 1, int $perPage = 25): array
    {
        $params = [':workspace_id' => $workspaceId, ':pipeline_stage_id' => $stageId];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `pipeline_stage_id` = :pipeline_stage_id';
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

    public function pipelineValue(string $workspaceId): float
    {
        $params = [':workspace_id' => $workspaceId];
        $sql = 'SELECT COALESCE(SUM(`value`), 0) AS total FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `pipeline_stage_id` NOT IN (';
        $sql .= 'SELECT `id` FROM `pipeline_stages` WHERE `workspace_id` = :workspace_id AND `is_closed_won` = 1)';
        $sql .= ' AND `pipeline_stage_id` NOT IN (';
        $sql .= 'SELECT `id` FROM `pipeline_stages` WHERE `workspace_id` = :workspace_id AND `is_closed_lost` = 1)';
        $row = $this->db->queryFirst($sql, $params);
        return (float) ($row['total'] ?? 0);
    }

    public function countWonDeals(string $workspaceId): int
    {
        return $this->countByClosedStage($workspaceId, true);
    }

    public function countLostDeals(string $workspaceId): int
    {
        return $this->countByClosedStage($workspaceId, false);
    }

    protected function countByClosedStage(string $workspaceId, bool $won): int
    {
        $flag = $won ? 'is_closed_won' : 'is_closed_lost';
        $params = [':workspace_id' => $workspaceId];
        $sql = 'SELECT COUNT(*) AS cnt FROM `' . $this->table . '` d';
        $sql .= ' JOIN `pipeline_stages` s ON s.`id` = d.`pipeline_stage_id`';
        $sql .= ' WHERE d.`workspace_id` = :workspace_id AND s.`workspace_id` = :workspace_id AND s.`' . $flag . '` = 1';
        $row = $this->db->queryFirst($sql, $params);
        return (int) ($row['cnt'] ?? 0);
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

    public function leadOwnerId(string $workspaceId, string $leadId): ?string
    {
        $row = $this->db->queryFirst(
            'SELECT owner_id FROM leads WHERE id = ? AND workspace_id = ? LIMIT 1',
            [$leadId, $workspaceId]
        );
        $owner = (string) ($row['owner_id'] ?? '');
        return $owner === '' ? null : $owner;
    }
}
