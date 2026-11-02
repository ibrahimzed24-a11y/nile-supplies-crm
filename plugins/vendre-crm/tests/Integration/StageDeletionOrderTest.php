<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\PipelineStageService;
use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\PipelineStageRepository;

/**
 * Stage deletion checks the workspace first and the deals second.
 */
final class StageDeletionOrderTest extends IntegrationTestCase
{
    private function repo(): PipelineStageRepository
    {
        return new PipelineStageRepository($this->db);
    }

    private function service(): PipelineStageService
    {
        return new PipelineStageService($this->repo(), new AuditLogRepository($this->db));
    }

    private function addStage(string $workspaceId, string $id): void
    {
        $this->db->execute('INSERT INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`, `sort_order`) VALUES (?, ?, ?, ?, 1)', [$id, $workspaceId, $id, $id]);
    }

    private function addDeal(string $workspaceId, string $stageId, string $name): string
    {
        return (string) $this->dealService()->createDeal($workspaceId, ['name' => $name, 'pipeline_stage_id' => $stageId], $this->userId)->id;
    }

    private function stageExists(string $id): bool
    {
        return $this->db->queryFirst('SELECT id FROM `pipeline_stages` WHERE `id` = ?', [$id]) !== null;
    }

    private function dealStage(string $dealId): ?string
    {
        $row = $this->db->queryFirst('SELECT pipeline_stage_id FROM `deals` WHERE `id` = ?', [$dealId]);
        return $row === null ? null : (string) $row['pipeline_stage_id'];
    }

    public function testSameWorkspaceStageWithDealsIsRejectedWithItsDealCount(): void
    {
        $this->addStage($this->workspaceId, 'st-a');
        $deal = $this->addDeal($this->workspaceId, 'st-a', 'Open deal');

        try {
            $this->repo()->deleteInWorkspace($this->workspaceId, 'st-a');
            $this->fail('A stage with deals was deleted.');
        } catch (DeletionBlockedException $e) {
            $this->assertSame(1, $e->counts['deals'] ?? null);
        }
        $this->assertTrue($this->stageExists('st-a'));
        $this->assertSame('st-a', $this->dealStage($deal));
    }

    public function testForeignStageWithDealsIsNotFoundAndRevealsNoDealCount(): void
    {
        $this->addStage($this->workspaceIdB, 'st-b');
        $deal = $this->addDeal($this->workspaceIdB, 'st-b', 'Agency deal');

        // No DeletionBlockedException: it carries the deal count of a stage the caller does not own.
        $this->assertFalse($this->repo()->deleteInWorkspace($this->workspaceId, 'st-b'));
        $this->assertFalse($this->service()->deleteStage($this->workspaceId, 'st-b', $this->userId));

        $this->assertTrue($this->stageExists('st-b'));
        $this->assertSame('st-b', $this->dealStage($deal));
    }

    public function testForeignUnusedStageAndMissingStageAreNotDeleted(): void
    {
        $this->addStage($this->workspaceIdB, 'st-b-free');

        $this->assertFalse($this->repo()->deleteInWorkspace($this->workspaceId, 'st-b-free'));
        $this->assertFalse($this->repo()->deleteInWorkspace($this->workspaceId, 'no-such-stage'));
        $this->assertTrue($this->stageExists('st-b-free'));
    }

    public function testUnusedSameWorkspaceStageIsDeletedAndNeighboursStay(): void
    {
        $this->addStage($this->workspaceId, 'st-free');
        $this->addStage($this->workspaceId, 'st-used');
        $this->addStage($this->workspaceIdB, 'st-b');
        $this->addDeal($this->workspaceId, 'st-used', 'Keeps its stage');

        $this->assertTrue($this->service()->deleteStage($this->workspaceId, 'st-free', $this->userId));

        $this->assertFalse($this->stageExists('st-free'));
        $this->assertTrue($this->stageExists('st-used'));
        $this->assertTrue($this->stageExists('st-b'));
    }
}
