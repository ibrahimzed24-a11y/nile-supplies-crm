<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\PipelineStageService;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\PipelineStageRepository;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\PipelinePage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class PipelineAdminPageTest extends IntegrationTestCase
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

    /** @param array<string, mixed> $fields */
    private function move(array $fields): array
    {
        return ['op' => 'move', AdminGuard::NONCE_FIELD => 'ok-' . PipelinePage::ACTION_MOVE] + $fields;
    }

    private function stageOf(string $workspaceId, string $dealId): ?string
    {
        return $this->dealService()->getDeal($workspaceId, $dealId)?->pipelineStageId;
    }

    public function testBoardEscapesAndShowsOnlyTheActiveWorkspace(): void
    {
        $a = $this->addStage($this->workspaceId, 'st-a', '<b>Stage A</b>');
        $b = $this->addStage($this->workspaceIdB, 'st-b', 'Agency Stage');
        $this->addDeal($this->workspaceId, $a, '<script>alert(1)</script> Deal');
        $this->addDeal($this->workspaceIdB, $b, 'Agency Deal');

        $html = $this->pipelinePage('admin', 'admin')->render($this->actingUser(), $this->workspaceId, []);

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Deal', $html);
        $this->assertStringContainsString('&lt;b&gt;Stage A&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('Agency Deal', $html);
        $this->assertStringNotContainsString('Agency Stage', $html);
    }

    public function testViewOnlySeesNoMoveForm(): void
    {
        $a = $this->addStage($this->workspaceId, 'st-a', 'New');
        $this->addDeal($this->workspaceId, $a, 'Visible Deal');
        $html = $this->pipelinePage('view_only')->render($this->actingUser(), $this->workspaceId, []);

        $this->assertStringContainsString('Visible Deal', $html);
        $this->assertStringNotContainsString('name="op" value="move"', $html);
    }

    public function testSalesSeesMoveFormWithItsNonce(): void
    {
        $a = $this->addStage($this->workspaceId, 'st-a', 'New');
        $this->addDeal($this->workspaceId, $a, 'Movable');
        $html = $this->pipelinePage('sales')->render($this->actingUser(), $this->workspaceId, []);

        $this->assertStringContainsString('value="ok-' . PipelinePage::ACTION_MOVE . '"', $html);
    }

    public function testRenderForANonMemberWorkspaceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->pipelinePage('admin')->render($this->actingUser(), $this->workspaceIdB, []);
    }

    public function testUnknownNoticeIsNotEchoed(): void
    {
        $this->addStage($this->workspaceId, 'st-a', 'New');
        $html = $this->pipelinePage('admin')->render($this->actingUser(), $this->workspaceId, ['vendre_notice' => '<i>x</i>']);
        $this->assertStringNotContainsString('<i>x</i>', $html);
    }

    public function testMoveWithinTheWorkspace(): void
    {
        $a = $this->addStage($this->workspaceId, 'st-a', 'New', 1);
        $b = $this->addStage($this->workspaceId, 'st-a2', 'Won', 2);
        $deal = $this->addDeal($this->workspaceId, $a, 'Deal');

        $notice = $this->pipelinePage('sales')->handle($this->actingUser(), $this->workspaceId, $this->move(['deal_id' => $deal, 'stage_id' => $b]));

        $this->assertSame('moved', $notice);
        $this->assertSame($b, $this->stageOf($this->workspaceId, $deal));
    }

    public function testMoveToAStageOfAnotherWorkspaceIsRefused(): void
    {
        $a = $this->addStage($this->workspaceId, 'st-a', 'New');
        $foreign = $this->addStage($this->workspaceIdB, 'st-b', 'Agency Stage');
        $deal = $this->addDeal($this->workspaceId, $a, 'Deal');

        $notice = $this->pipelinePage('admin', 'admin')->handle($this->actingUser(), $this->workspaceId, $this->move(['deal_id' => $deal, 'stage_id' => $foreign]));

        $this->assertSame('invalid_stage', $notice);
        $this->assertSame($a, $this->stageOf($this->workspaceId, $deal));
    }

    public function testMovingADealOfAnotherWorkspaceIsNotFound(): void
    {
        $a = $this->addStage($this->workspaceId, 'st-a', 'New');
        $b = $this->addStage($this->workspaceIdB, 'st-b', 'Agency Stage');
        $foreignDeal = $this->addDeal($this->workspaceIdB, $b, 'Agency Deal');

        $notice = $this->pipelinePage('admin', 'admin')->handle($this->actingUser(), $this->workspaceId, $this->move(['deal_id' => $foreignDeal, 'stage_id' => $a]));

        $this->assertSame('not_found', $notice);
        $this->assertSame($b, $this->stageOf($this->workspaceIdB, $foreignDeal));
    }

    public function testViewOnlyCannotMove(): void
    {
        $a = $this->addStage($this->workspaceId, 'st-a', 'New', 1);
        $b = $this->addStage($this->workspaceId, 'st-a2', 'Won', 2);
        $deal = $this->addDeal($this->workspaceId, $a, 'Deal');
        try {
            $this->pipelinePage('view_only')->handle($this->actingUser(), $this->workspaceId, $this->move(['deal_id' => $deal, 'stage_id' => $b]));
            $this->fail('view_only moved a deal.');
        } catch (AccessDeniedException) {
        }
        $this->assertSame($a, $this->stageOf($this->workspaceId, $deal));
    }

    public function testMoveWithForgedOrSeedNonceIsDenied(): void
    {
        $a = $this->addStage($this->workspaceId, 'st-a', 'New', 1);
        $b = $this->addStage($this->workspaceId, 'st-a2', 'Won', 2);
        $deal = $this->addDeal($this->workspaceId, $a, 'Deal');
        $page = $this->pipelinePage('admin');
        foreach (['forged', 'ok-' . PipelinePage::ACTION_SEED] as $nonce) {
            try {
                $page->handle($this->actingUser(), $this->workspaceId, ['op' => 'move', AdminGuard::NONCE_FIELD => $nonce, 'deal_id' => $deal, 'stage_id' => $b]);
                $this->fail('Nonce ' . $nonce . ' was accepted.');
            } catch (AccessDeniedException) {
            }
        }
        $this->assertSame($a, $this->stageOf($this->workspaceId, $deal));
    }

    public function testAdminSeedsDefaultStagesOnce(): void
    {
        $page = $this->pipelinePage('admin');
        $seed = ['op' => 'seed', AdminGuard::NONCE_FIELD => 'ok-' . PipelinePage::ACTION_SEED];

        $this->assertSame('seeded', $page->handle($this->actingUser(), $this->workspaceId, $seed));
        $count = count($this->stageService()->listStages($this->workspaceId));
        $this->assertGreaterThan(0, $count);
        $this->assertSame('exists', $page->handle($this->actingUser(), $this->workspaceId, $seed));
        $this->assertSame($count, count($this->stageService()->listStages($this->workspaceId)));
        $this->assertSame([], $this->stageService()->listStages($this->workspaceIdB));
    }

    public function testManagerCannotSeedStages(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->pipelinePage('manager')->handle($this->actingUser(), $this->workspaceId, ['op' => 'seed', AdminGuard::NONCE_FIELD => 'ok-' . PipelinePage::ACTION_SEED]);
    }

    public function testEmptyBoardShowsSeedButtonOnlyToAdmins(): void
    {
        $this->assertStringContainsString('name="op" value="seed"', $this->pipelinePage('admin')->render($this->actingUser(), $this->workspaceId, []));
        $this->assertStringNotContainsString('name="op" value="seed"', $this->pipelinePage('sales')->render($this->actingUser(), $this->workspaceId, []));
    }

    public function testUnknownOperationIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->pipelinePage('admin')->handle($this->actingUser(), $this->workspaceId, ['op' => 'drop', AdminGuard::NONCE_FIELD => 'ok-' . PipelinePage::ACTION_MOVE]);
    }
}
