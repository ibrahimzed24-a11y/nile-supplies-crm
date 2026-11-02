<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\PipelineStageService;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\PipelineStageRepository;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\PipelinePage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class PipelineStagesAdminTest extends IntegrationTestCase
{
    private function pipelinePage(string $roleA = 'admin', ?string $roleB = null): PipelinePage
    {
        $roles = [$this->workspaceId => $roleA];
        if ($roleB !== null) {
            $roles[$this->workspaceIdB] = $roleB;
        }
        $perms = new FakePermissionRepository([
            FakePermissionRepository::workspace($this->workspaceId, 'VENDRE Sales'),
            FakePermissionRepository::workspace($this->workspaceIdB, 'Agency Sales'),
        ], $roles);
        $guard = new AdminGuard($perms, static fn (string $nonce, string $action): bool => $nonce === 'ok-' . $action);
        return new PipelinePage(
            $this->dealService(),
            $this->stageService(),
            $guard,
            static fn (string $action): string => '<input type="hidden" name="_vendre_nonce" value="ok-' . $action . '">',
            'https://example.test/wp-admin/admin-post.php',
        );
    }

    private function stageService(): PipelineStageService
    {
        return new PipelineStageService(new PipelineStageRepository($this->db), new AuditLogRepository($this->db));
    }

    private function actingUser(): User
    {
        return new User($this->userId, 'admin@test.test', '', 'Admin', 'admin', true, new \DateTimeImmutable());
    }

    private function addStage(string $workspaceId, string $id, string $name, int $order = 1): string
    {
        $this->db->execute('INSERT INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`, `sort_order`) VALUES (?, ?, ?, ?, ?)', [$id, $workspaceId, $name, $id, $order]);
        return $id;
    }

    private function addDeal(string $workspaceId, string $stageId, string $name): string
    {
        return (string) $this->dealService()->createDeal($workspaceId, ['name' => $name, 'pipeline_stage_id' => $stageId], $this->userId)->id;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function stageOp(string $op, string $nonceAction, array $fields = []): array
    {
        return ['op' => $op, AdminGuard::NONCE_FIELD => 'ok-' . $nonceAction] + $fields;
    }

    /** @return list<string> */
    private function stageIds(string $workspaceId): array
    {
        return array_map(static fn ($s): string => (string) $s->id, $this->stageService()->listStages($workspaceId));
    }

    public function testAdminCreatesStageAtTheEndOfItsOwnWorkspace(): void
    {
        $this->addStage($this->workspaceId, 'st-a', 'New', 1);
        $result = $this->pipelinePage('admin')->handle($this->actingUser(), $this->workspaceId, $this->stageOp('create_stage', PipelinePage::ACTION_STAGE_CREATE, ['name' => 'Demo', 'color' => '#123ABC']));

        $this->assertSame('stage_created', $result);
        $stages = $this->stageService()->listStages($this->workspaceId);
        $this->assertCount(2, $stages);
        $this->assertSame('Demo', $stages[1]->name);
        $this->assertSame(2, $stages[1]->sortOrder);
        $this->assertSame('#123ABC', $stages[1]->color);
        $this->assertSame([], $this->stageService()->listStages($this->workspaceIdB));
    }

    public function testInvalidStageInputIsRefusedAndNothingIsWritten(): void
    {
        $page = $this->pipelinePage('admin');
        $bad = [
            ['name' => ''],
            ['name' => str_repeat('x', 101)],
            ['name' => 'Colour', 'color' => 'red'],
            ['name' => 'Both', 'is_closed_won' => '1', 'is_closed_lost' => '1'],
        ];
        foreach ($bad as $fields) {
            $this->assertSame('invalid', $page->handle($this->actingUser(), $this->workspaceId, $this->stageOp('create_stage', PipelinePage::ACTION_STAGE_CREATE, $fields)));
        }
        $this->assertSame([], $this->stageService()->listStages($this->workspaceId));
    }

    public function testAdminUpdatesStage(): void
    {
        $this->addStage($this->workspaceId, 'st-a', 'Old');
        $result = $this->pipelinePage('admin')->handle($this->actingUser(), $this->workspaceId, $this->stageOp('update_stage', PipelinePage::ACTION_STAGE_UPDATE, ['stage_id' => 'st-a', 'name' => 'Renamed', 'color' => '#00AA00', 'is_closed_won' => '1']));

        $this->assertSame('stage_updated', $result);
        $stage = $this->stageService()->getStage($this->workspaceId, 'st-a');
        $this->assertNotNull($stage);
        $this->assertSame('Renamed', $stage->name);
        $this->assertSame('#00AA00', $stage->color);
        $this->assertTrue($stage->isClosedWon);
        $this->assertFalse($stage->isClosedLost);
    }

    public function testReorderSwapsWithTheNeighbourOnly(): void
    {
        $this->addStage($this->workspaceId, 'st-1', 'One', 1);
        $this->addStage($this->workspaceId, 'st-2', 'Two', 2);
        $this->addStage($this->workspaceId, 'st-3', 'Three', 3);
        $this->addStage($this->workspaceIdB, 'st-b', 'Agency', 1);
        $page = $this->pipelinePage('admin');

        $this->assertSame('stage_reordered', $page->handle($this->actingUser(), $this->workspaceId, $this->stageOp('reorder_stage', PipelinePage::ACTION_STAGE_REORDER, ['stage_id' => 'st-3', 'direction' => 'up'])));
        $this->assertSame(['st-1', 'st-3', 'st-2'], $this->stageIds($this->workspaceId));

        $this->assertSame('stage_reordered', $page->handle($this->actingUser(), $this->workspaceId, $this->stageOp('reorder_stage', PipelinePage::ACTION_STAGE_REORDER, ['stage_id' => 'st-1', 'direction' => 'up'])));
        $this->assertSame(['st-1', 'st-3', 'st-2'], $this->stageIds($this->workspaceId));

        $this->assertSame('invalid', $page->handle($this->actingUser(), $this->workspaceId, $this->stageOp('reorder_stage', PipelinePage::ACTION_STAGE_REORDER, ['stage_id' => 'st-1', 'direction' => 'sideways'])));
        $this->assertSame(['st-b'], $this->stageIds($this->workspaceIdB));
    }

    public function testAdminDeletesAnEmptyStage(): void
    {
        $this->addStage($this->workspaceId, 'st-a', 'Empty');
        $result = $this->pipelinePage('admin')->handle($this->actingUser(), $this->workspaceId, $this->stageOp('delete_stage', PipelinePage::ACTION_STAGE_DELETE, ['stage_id' => 'st-a']));

        $this->assertSame('stage_deleted', $result);
        $this->assertNull($this->stageService()->getStage($this->workspaceId, 'st-a'));
    }

    public function testDeletingAStageWithDealsIsBlocked(): void
    {
        $stage = $this->addStage($this->workspaceId, 'st-a', 'Busy');
        $deal = $this->addDeal($this->workspaceId, $stage, 'Open deal');

        $result = $this->pipelinePage('admin')->handle($this->actingUser(), $this->workspaceId, $this->stageOp('delete_stage', PipelinePage::ACTION_STAGE_DELETE, ['stage_id' => $stage]));
        $this->assertSame('blocked', $result);
        $this->assertNotNull($this->stageService()->getStage($this->workspaceId, $stage));
        $this->assertSame($stage, $this->dealService()->getDeal($this->workspaceId, $deal)?->pipelineStageId);

        try {
            $this->stageService()->deleteStage($this->workspaceId, $stage);
            $this->fail('A stage with deals was deleted through the service.');
        } catch (DeletionBlockedException) {
        }
        $this->assertSame(1, (new PipelineStageRepository($this->db))->countDeals($this->workspaceId, $stage));
    }

    public function testForeignStageIdIsNotFoundAndUnchanged(): void
    {
        $this->addStage($this->workspaceId, 'st-a', 'Mine', 1);
        $this->addStage($this->workspaceIdB, 'st-b', 'Agency', 1);
        $page = $this->pipelinePage('admin', 'admin');
        $ops = [
            ['update_stage', PipelinePage::ACTION_STAGE_UPDATE, ['stage_id' => 'st-b', 'name' => 'Hijacked']],
            ['reorder_stage', PipelinePage::ACTION_STAGE_REORDER, ['stage_id' => 'st-b', 'direction' => 'down']],
            ['delete_stage', PipelinePage::ACTION_STAGE_DELETE, ['stage_id' => 'st-b']],
            ['delete_stage', PipelinePage::ACTION_STAGE_DELETE, ['stage_id' => 'missing']],
        ];
        foreach ($ops as [$op, $action, $fields]) {
            $this->assertSame('stage_not_found', $page->handle($this->actingUser(), $this->workspaceId, $this->stageOp($op, $action, $fields)));
        }
        $this->assertSame('Agency', $this->stageService()->getStage($this->workspaceIdB, 'st-b')?->name);

        $this->expectException(\DomainException::class);
        $this->stageService()->updateStage($this->workspaceId, 'st-b', ['name' => 'Hijacked']);
    }

    public function testDealCannotBeMovedToAStageOfAnotherWorkspace(): void
    {
        $mine = $this->addStage($this->workspaceId, 'st-a', 'Mine');
        $this->addStage($this->workspaceIdB, 'st-b', 'Agency');
        $deal = $this->addDeal($this->workspaceId, $mine, 'Deal');

        try {
            $this->dealService()->moveDealToStage($this->workspaceId, $deal, 'st-b', $this->userId);
            $this->fail('A deal was moved to a stage of another workspace.');
        } catch (\DomainException | \InvalidArgumentException) {
        }
        $this->assertSame($mine, $this->dealService()->getDeal($this->workspaceId, $deal)?->pipelineStageId);
    }

    public function testManagerAndSalesCannotManageStages(): void
    {
        $this->addStage($this->workspaceId, 'st-a', 'Keep', 1);
        $ops = [
            ['create_stage', PipelinePage::ACTION_STAGE_CREATE, ['name' => 'Sneaky']],
            ['update_stage', PipelinePage::ACTION_STAGE_UPDATE, ['stage_id' => 'st-a', 'name' => 'Sneaky']],
            ['reorder_stage', PipelinePage::ACTION_STAGE_REORDER, ['stage_id' => 'st-a', 'direction' => 'down']],
            ['delete_stage', PipelinePage::ACTION_STAGE_DELETE, ['stage_id' => 'st-a']],
        ];
        foreach (['manager', 'sales', 'view_only'] as $role) {
            foreach ($ops as [$op, $action, $fields]) {
                try {
                    $this->pipelinePage($role)->handle($this->actingUser(), $this->workspaceId, $this->stageOp($op, $action, $fields));
                    $this->fail($role . ' could run ' . $op . '.');
                } catch (AccessDeniedException) {
                }
            }
        }
        $this->assertSame(['st-a'], $this->stageIds($this->workspaceId));
        $this->assertSame('Keep', $this->stageService()->getStage($this->workspaceId, 'st-a')?->name);
    }

    public function testForgedOrWrongNonceIsDenied(): void
    {
        $this->addStage($this->workspaceId, 'st-a', 'Keep');
        foreach (['forged', 'ok-' . PipelinePage::ACTION_MOVE, 'ok-' . PipelinePage::ACTION_STAGE_UPDATE] as $nonce) {
            try {
                $this->pipelinePage('admin')->handle($this->actingUser(), $this->workspaceId, ['op' => 'delete_stage', AdminGuard::NONCE_FIELD => $nonce, 'stage_id' => 'st-a']);
                $this->fail('Nonce ' . $nonce . ' was accepted.');
            } catch (AccessDeniedException) {
            }
        }
        $this->assertNotNull($this->stageService()->getStage($this->workspaceId, 'st-a'));
    }

    public function testStageManagerIsEscapedAndShownOnlyToAdmins(): void
    {
        $this->addStage($this->workspaceId, 'st-a', '<b>Stage "A"</b>');
        $admin = $this->pipelinePage('admin')->render($this->actingUser(), $this->workspaceId, []);
        $sales = $this->pipelinePage('sales')->render($this->actingUser(), $this->workspaceId, []);

        $this->assertStringContainsString('name="op" value="update_stage"', $admin);
        $this->assertStringContainsString('name="op" value="create_stage"', $admin);
        $this->assertStringContainsString('value="ok-' . PipelinePage::ACTION_STAGE_DELETE . '"', $admin);
        $this->assertStringContainsString('&lt;b&gt;Stage &quot;A&quot;&lt;/b&gt;', $admin);
        $this->assertStringNotContainsString('<b>Stage', $admin);
        $this->assertStringNotContainsString('update_stage', $sales);
        $this->assertStringNotContainsString('create_stage', $sales);
    }

    public function testBlockedAndStageNoticesAreShown(): void
    {
        $this->addStage($this->workspaceId, 'st-a', 'New');
        $html = $this->pipelinePage('admin')->render($this->actingUser(), $this->workspaceId, ['vendre_notice' => 'blocked']);
        $this->assertStringContainsString('notice-error', $html);
        $this->assertStringContainsString('still has deals', $html);
    }
}
