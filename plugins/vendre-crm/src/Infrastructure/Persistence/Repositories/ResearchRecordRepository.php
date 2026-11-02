<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\ResearchRecord;
use Vendre\Crm\Domain\RepositoryInterfaces\ResearchRecordRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;

class ResearchRecordRepository extends BaseRepository implements ResearchRecordRepositoryInterface
{
    protected string $table = 'research_records';
    protected string $entityClass = ResearchRecord::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'related_type', 'related_id', 'source',
        'reference_url', 'date_researched', 'evidence', 'verification_status',
        'confidence_level', 'reviewer_id', 'next_verification_date',
        'created_by', 'created_at', 'updated_at',
    ];

    /**
     * A research record points at one organization, contact, lead or deal of the
     * same workspace, and its reviewer (if any) is an active member of that workspace,
     * whoever calls save().
     *
     * @param array<string, mixed> $values
     */
    protected function assertReferencesInWorkspace(array $values, string $workspaceId): void
    {
        parent::assertReferencesInWorkspace($values, $workspaceId);
        $table = ActivityRepository::RELATED_TABLES[(string) ($values['related_type'] ?? '')] ?? null;
        if ($table === null) {
            throw new InvalidRelationshipException('Unknown related record type.');
        }
        $relatedId = (string) ($values['related_id'] ?? '');
        $sql = sprintf('SELECT 1 FROM `%s` WHERE `id` = ? AND `workspace_id` = ? LIMIT 1', $table);
        if ($relatedId === '' || $this->db->queryFirst($sql, [$relatedId, $workspaceId]) === null) {
            throw new CrossWorkspaceAccessException('A linked record does not belong to this workspace.');
        }
        $reviewer = (string) ($values['reviewer_id'] ?? '');
        if ($reviewer !== '' && !$this->isActiveMember($workspaceId, $reviewer)) {
            throw new InvalidRelationshipException('The reviewer is not a member of this workspace.');
        }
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

    protected function buildEntity(array $row): object
    {
        return new ResearchRecord(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['related_type'],
            $row['related_id'],
            $row['source'],
            $row['reference_url'] ?? null,
            $row['date_researched'] ? new \DateTimeImmutable($row['date_researched']) : null,
            $row['evidence'] ?? null,
            $row['verification_status'],
            $row['confidence_level'] !== null ? (int) $row['confidence_level'] : null,
            $row['reviewer_id'] ?? null,
            $row['next_verification_date'] ? new \DateTimeImmutable($row['next_verification_date']) : null,
            $row['created_by'] ?? null,
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
            $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var ResearchRecord $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'related_type' => $entity->relatedType,
            'related_id' => $entity->relatedId,
            'source' => $entity->source,
            'reference_url' => $entity->referenceUrl,
            'date_researched' => $entity->dateResearched?->format('Y-m-d'),
            'evidence' => $entity->evidence,
            'verification_status' => $entity->verificationStatus,
            'confidence_level' => $entity->confidenceLevel,
            'reviewer_id' => $entity->reviewerId,
            'next_verification_date' => $entity->nextVerificationDate?->format('Y-m-d'),
            'created_by' => $entity->createdBy,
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

    public function findByRelated(string $workspaceId, string $relatedType, string $relatedId): array
    {
        $params = [':workspace_id' => $workspaceId, ':related_type' => $relatedType, ':related_id' => $relatedId];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `related_type` = :related_type AND `related_id` = :related_id';
        $sql .= ' ORDER BY `created_at` DESC';
        return $this->fetchAll($sql, $params);
    }

    public function findByVerificationStatus(string $workspaceId, string $status): array
    {
        return $this->findByWorkspace($workspaceId, ['verification_status' => $status]);
    }

    public function findDueForVerification(string $workspaceId): array
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $params = [':workspace_id' => $workspaceId, ':today' => $today];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `next_verification_date` <= :today';
        $sql .= ' ORDER BY `next_verification_date` ASC';
        return $this->fetchAll($sql, $params);
    }
}
