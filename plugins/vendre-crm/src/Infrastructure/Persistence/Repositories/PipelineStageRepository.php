<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\PipelineStage;
use Vendre\Crm\Domain\RepositoryInterfaces\PipelineStageRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;

class PipelineStageRepository extends BaseRepository implements PipelineStageRepositoryInterface
{
    protected string $table = 'pipeline_stages';
    protected string $entityClass = PipelineStage::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'workspace_id', 'name', 'slug', 'sort_order', 'color',
        'is_default', 'is_closed_won', 'is_closed_lost', 'created_at', 'updated_at',
    ];

    protected function buildEntity(array $row): object
    {
        return new PipelineStage(
            $row['id'] ?? null,
            $row['workspace_id'],
            $row['name'],
            $row['slug'],
            (int) ($row['sort_order'] ?? 0),
            $row['color'] ?? null,
            (bool) ($row['is_default'] ?? 0),
            (bool) ($row['is_closed_won'] ?? 0),
            (bool) ($row['is_closed_lost'] ?? 0),
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
            $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var PipelineStage $entity */
        return [
            'workspace_id' => $entity->workspaceId,
            'name' => $entity->name,
            'slug' => $entity->slug,
            'sort_order' => $entity->sortOrder,
            'color' => $entity->color,
            'is_default' => $entity->isDefault ? 1 : 0,
            'is_closed_won' => $entity->isClosedWon ? 1 : 0,
            'is_closed_lost' => $entity->isClosedLost ? 1 : 0,
            'created_at' => $entity->createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $entity->updatedAt?->format('Y-m-d H:i:s'),
        ];
    }

    public function findByWorkspace(string $workspaceId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $params = [':workspace_id' => $workspaceId];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id';
        $sql .= ' ORDER BY `sort_order` ASC, `name` ASC';
        $sql = $this->applyPagination($sql, $page, $perPage);
        return $this->fetchAll($sql, $params);
    }

    public function countByWorkspace(string $workspaceId, array $filters = []): int
    {
        $params = [':workspace_id' => $workspaceId];
        $sql = 'SELECT COUNT(*) AS cnt FROM `' . $this->table . '` WHERE `workspace_id` = :workspace_id';
        $row = $this->db->queryFirst($sql, $params);
        return (int) ($row['cnt'] ?? 0);
    }

    public function findDefaultStages(string $workspaceId): array
    {
        return $this->findByWorkspace($workspaceId, [], 1, 100);
    }

    public function findBySlug(string $workspaceId, string $slug): ?PipelineStage
    {
        $params = [':workspace_id' => $workspaceId, ':slug' => $slug];
        $sql = 'SELECT ' . $this->selectColumns() . ' FROM `' . $this->table . '`';
        $sql .= ' WHERE `workspace_id` = :workspace_id AND `slug` = :slug LIMIT 1';
        $row = $this->db->queryFirst($sql, $params);
        return $row === null ? null : $this->buildEntity($row);
    }

    /**
     * Deals that point at this stage. Counted on the stage id alone, so a legacy deal of
     * another workspace that still references it also keeps the stage from being deleted.
     */
    public function countDeals(string $workspaceId, string $stageId): int
    {
        if ($workspaceId === '' || $stageId === '') {
            return 0;
        }
        $row = $this->db->queryFirst('SELECT COUNT(*) AS cnt FROM `deals` WHERE `pipeline_stage_id` = ?', [$stageId]);
        return (int) ($row['cnt'] ?? 0);
    }

    /**
     * A stage of another workspace (or a missing one) returns false and reveals nothing.
     * A stage of this workspace that still holds deals is never deleted: the deals would point at nothing.
     *
     * @throws DeletionBlockedException
     */
    public function deleteInWorkspace(string $workspaceId, string $id): bool
    {
        // The workspace comes first: a stage that is not in it is simply not found, and its deals are never counted.
        if ($this->findInWorkspace($workspaceId, $id) === null) {
            return false;
        }
        $deals = $this->countDeals($workspaceId, $id);
        if ($deals > 0) {
            throw new DeletionBlockedException('This pipeline stage still has deals.', ['deals' => $deals]);
        }
        return parent::deleteInWorkspace($workspaceId, $id);
    }
}
