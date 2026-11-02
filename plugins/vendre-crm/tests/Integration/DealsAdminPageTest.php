<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\Repositories\PipelineStageRepository;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\DealsPage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class DealsAdminPageTest extends IntegrationTestCase
{
    private function page(string $roleA = 'admin', ?string $roleB = null): DealsPage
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
        return new DealsPage(
            $this->dealService(),
            new PipelineStageRepository($this->db),
            $this->orgService(),
            $this->contactService(),
            $this->leadService(),
            $guard,
            static fn (string $action): string => '<input type="hidden" name="_vendre_nonce" value="ok-' . $action . '">',
            'https://example.test/wp-admin/admin-post.php',
        );
    }

    private function user(): User
    {
        return new User($this->userId, 'admin@test.test', '', 'Admin', 'admin', true, new \DateTimeImmutable());
    }

    private function stage(string $workspaceId, string $id, string $name): string
    {
        $this->db->execute('INSERT INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`) VALUES (?, ?, ?, ?)', [$id, $workspaceId, $name, $id]);
        return $id;
    }

    /** @param array<string, mixed> $fields */
    private function form(string $op, array $fields = []): array
    {
        $action = $op === 'delete' ? DealsPage::ACTION_DELETE : DealsPage::ACTION_CREATE;
        return ['op' => $op, AdminGuard::NONCE_FIELD => 'ok-' . $action] + $fields;
    }

    private function countDealsIn(string $workspaceId): int
    {
        return $this->dealService()->countDeals($workspaceId);
    }

    public function testListEscapesAndShowsOnlyTheActiveWorkspace(): void
    {
        $a = $this->stage($this->workspaceId, 'st-a', 'Prospect');
        $b = $this->stage($this->workspaceIdB, 'st-b', 'Agency Stage');
        $this->dealService()->createDeal($this->workspaceId, ['name' => '<img src=x onerror=alert(1)>', 'pipeline_stage_id' => $a], $this->userId);
        $this->dealService()->createDeal($this->workspaceIdB, ['name' => 'Agency Deal', 'pipeline_stage_id' => $b], $this->userId);

        $html = $this->page('admin', 'admin')->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('Agency Deal', $html);
        $this->assertStringNotContainsString('Agency Stage', $html);
    }

    public function testViewOnlySeesNoForms(): void
    {
        $this->stage($this->workspaceId, 'st-a', 'Prospect');
        $html = $this->page('view_only')->render($this->user(), $this->workspaceId, []);

        $this->assertStringNotContainsString('name="op" value="create"', $html);
        $this->assertStringNotContainsString('name="op" value="delete"', $html);
    }

    public function testRenderForANonMemberWorkspaceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->render($this->user(), $this->workspaceIdB, []);
    }

    public function testCreateWithOwnReferences(): void
    {
        $stage = $this->stage($this->workspaceId, 'st-a', 'Prospect');
        $org = $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Own Org'], $this->userId);
        $contact = $this->contactService()->createContact($this->workspaceId, ['first_name' => 'Own', 'last_name' => 'Person'], $this->userId);
        $lead = $this->leadService()->createLead($this->workspaceId, ['name' => 'Own Lead'], $this->userId);

        $notice = $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form('create', [
            'name' => 'Good Deal', 'pipeline_stage_id' => $stage, 'value' => '1500.50', 'currency' => 'egp', 'probability' => '40',
            'expected_close_date' => '2026-12-31', 'organization_id' => (string) $org->id, 'contact_id' => (string) $contact->id, 'lead_id' => (string) $lead->id,
        ]));

        $this->assertSame('created', $notice);
        $this->assertSame(1, $this->countDealsIn($this->workspaceId));
    }

    public function testForeignStageIsRejected(): void
    {
        $this->stage($this->workspaceId, 'st-a', 'Prospect');
        $foreign = $this->stage($this->workspaceIdB, 'st-b', 'Agency Stage');

        $notice = $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'pipeline_stage_id' => $foreign]));

        $this->assertSame('invalid_stage', $notice);
        $this->assertSame(0, $this->countDealsIn($this->workspaceId));
    }

    public function testForeignOrganizationContactAndLeadAreRejected(): void
    {
        $stage = $this->stage($this->workspaceId, 'st-a', 'Prospect');
        $org = $this->orgService()->createOrganization($this->workspaceIdB, ['name' => 'Foreign Org'], $this->userId);
        $contact = $this->contactService()->createContact($this->workspaceIdB, ['first_name' => 'B', 'last_name' => 'Side'], $this->userId);
        $lead = $this->leadService()->createLead($this->workspaceIdB, ['name' => 'Foreign Lead'], $this->userId);
        $page = $this->page('admin', 'admin');

        $this->assertSame('invalid_org', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'pipeline_stage_id' => $stage, 'organization_id' => (string) $org->id])));
        $this->assertSame('invalid_contact', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'pipeline_stage_id' => $stage, 'contact_id' => (string) $contact->id])));
        $this->assertSame('invalid_lead', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'pipeline_stage_id' => $stage, 'lead_id' => (string) $lead->id])));
        $this->assertSame(0, $this->countDealsIn($this->workspaceId));
        $this->assertSame(0, $this->countDealsIn($this->workspaceIdB));
    }

    public function testPostedWorkspaceIdIsIgnored(): void
    {
        $stage = $this->stage($this->workspaceId, 'st-a', 'Prospect');

        $notice = $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'Session Deal', 'pipeline_stage_id' => $stage, 'workspace_id' => $this->workspaceIdB]));

        $this->assertSame('created', $notice);
        $this->assertSame(1, $this->countDealsIn($this->workspaceId));
        $this->assertSame(0, $this->countDealsIn($this->workspaceIdB));
    }

    public function testForgedAndWrongNoncesCreateNothing(): void
    {
        $stage = $this->stage($this->workspaceId, 'st-a', 'Prospect');
        foreach (['forged', 'ok-' . DealsPage::ACTION_DELETE] as $nonce) {
            try {
                $this->page('admin')->handle($this->user(), $this->workspaceId, ['op' => 'create', AdminGuard::NONCE_FIELD => $nonce, 'name' => 'X', 'pipeline_stage_id' => $stage]);
                $this->fail('Expected AccessDeniedException');
            } catch (AccessDeniedException) {
            }
        }
        $this->assertSame(0, $this->countDealsIn($this->workspaceId));
    }

    public function testViewOnlyCannotCreate(): void
    {
        $stage = $this->stage($this->workspaceId, 'st-a', 'Prospect');
        try {
            $this->page('view_only')->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'pipeline_stage_id' => $stage]));
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
        }
        $this->assertSame(0, $this->countDealsIn($this->workspaceId));
    }

    public function testSalesCannotDelete(): void
    {
        $stage = $this->stage($this->workspaceId, 'st-a', 'Prospect');
        $deal = $this->dealService()->createDeal($this->workspaceId, ['name' => 'Keep', 'pipeline_stage_id' => $stage], $this->userId);
        try {
            $this->page('sales')->handle($this->user(), $this->workspaceId, $this->form('delete', ['id' => (string) $deal->id]));
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
        }
        $this->assertNotNull($this->dealService()->getDeal($this->workspaceId, (string) $deal->id));
    }

    public function testDeletingAnotherWorkspacesDealIsNotFound(): void
    {
        $stage = $this->stage($this->workspaceIdB, 'st-b', 'Agency Stage');
        $foreign = $this->dealService()->createDeal($this->workspaceIdB, ['name' => 'Foreign', 'pipeline_stage_id' => $stage], $this->userId);

        $notice = $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('delete', ['id' => (string) $foreign->id]));

        $this->assertSame('not_found', $notice);
        $this->assertNotNull($this->dealService()->getDeal($this->workspaceIdB, (string) $foreign->id));
    }

    public function testAdminDeletesOwnDeal(): void
    {
        $stage = $this->stage($this->workspaceId, 'st-a', 'Prospect');
        $deal = $this->dealService()->createDeal($this->workspaceId, ['name' => 'Gone', 'pipeline_stage_id' => $stage], $this->userId);

        $this->assertSame('deleted', $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form('delete', ['id' => (string) $deal->id])));
        $this->assertNull($this->dealService()->getDeal($this->workspaceId, (string) $deal->id));
    }

    public function testInvalidInputIsRejected(): void
    {
        $stage = $this->stage($this->workspaceId, 'st-a', 'Prospect');
        $page = $this->page('admin');
        $bad = [
            ['name' => ''],
            ['value' => '-5'],
            ['value' => '1e9'],
            ['currency' => 'US'],
            ['probability' => '101'],
            ['expected_close_date' => '2026-02-30'],
            ['name' => str_repeat('a', 256)],
        ];
        foreach ($bad as $fields) {
            $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', $fields + ['name' => 'X', 'pipeline_stage_id' => $stage])));
        }
        $this->assertSame('invalid_stage', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X'])));
        $this->assertSame(0, $this->countDealsIn($this->workspaceId));
    }

    public function testUnknownOperationIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->handle($this->user(), $this->workspaceId, ['op' => 'move', AdminGuard::NONCE_FIELD => 'ok-x']);
    }
}
