<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\LeadsPage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class LeadsAdminPageTest extends IntegrationTestCase
{
    private function page(string $roleA = 'admin', ?string $roleB = null): LeadsPage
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
        return new LeadsPage(
            $this->leadService(),
            $this->orgService(),
            $this->contactService(),
            $guard,
            static fn (string $action): string => '<input type="hidden" name="_vendre_nonce" value="ok-' . $action . '">',
            'https://example.test/wp-admin/admin-post.php',
        );
    }

    private function user(): User
    {
        return new User($this->userId, 'admin@test.test', '', 'Admin', 'admin', true, new \DateTimeImmutable());
    }

    /** @param array<string, mixed> $fields */
    private function form(string $op, array $fields = []): array
    {
        $action = $op === 'delete' ? LeadsPage::ACTION_DELETE : LeadsPage::ACTION_CREATE;
        return ['op' => $op, AdminGuard::NONCE_FIELD => 'ok-' . $action] + $fields;
    }

    private function countLeadsIn(string $workspaceId): int
    {
        return $this->leadService()->countLeads($workspaceId);
    }

    public function testListEscapesAndShowsOnlyTheActiveWorkspace(): void
    {
        $this->leadService()->createLead($this->workspaceId, ['name' => '<script>alert(1)</script>'], $this->userId);
        $this->leadService()->createLead($this->workspaceIdB, ['name' => 'Agency Lead'], $this->userId);

        $html = $this->page('admin', 'admin')->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('Agency Lead', $html);
    }

    public function testSelectsListOnlyThisWorkspace(): void
    {
        $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Own Org'], $this->userId);
        $this->orgService()->createOrganization($this->workspaceIdB, ['name' => 'Foreign Org'], $this->userId);
        $this->contactService()->createContact($this->workspaceId, ['first_name' => 'Own', 'last_name' => 'Person'], $this->userId);
        $this->contactService()->createContact($this->workspaceIdB, ['first_name' => 'Foreign', 'last_name' => 'Person'], $this->userId);

        $html = $this->page('admin', 'admin')->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('Own Org', $html);
        $this->assertStringContainsString('Own Person', $html);
        $this->assertStringNotContainsString('Foreign Org', $html);
        $this->assertStringNotContainsString('Foreign Person', $html);
    }

    public function testViewOnlySeesNoForms(): void
    {
        $this->leadService()->createLead($this->workspaceId, ['name' => 'Visible Lead'], $this->userId);
        $html = $this->page('view_only')->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('Visible Lead', $html);
        $this->assertStringNotContainsString('name="op" value="create"', $html);
        $this->assertStringNotContainsString('name="op" value="delete"', $html);
    }

    public function testRenderForANonMemberWorkspaceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->render($this->user(), $this->workspaceIdB, []);
    }

    public function testUnknownNoticeIsNotEchoed(): void
    {
        $html = $this->page('admin')->render($this->user(), $this->workspaceId, ['vendre_notice' => '<b>x</b>']);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    public function testCreateWithOwnReferences(): void
    {
        $org = $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Own Org'], $this->userId);
        $contact = $this->contactService()->createContact($this->workspaceId, ['first_name' => 'Own', 'last_name' => 'Person'], $this->userId);

        $notice = $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form('create', [
            'name' => 'Good Lead', 'organization_id' => (string) $org->id, 'contact_id' => (string) $contact->id, 'qualification_status' => 'qualified',
        ]));

        $this->assertSame('created', $notice);
        $this->assertSame(1, $this->countLeadsIn($this->workspaceId));
    }

    public function testForeignOrganizationIdIsRejected(): void
    {
        $foreign = $this->orgService()->createOrganization($this->workspaceIdB, ['name' => 'Foreign Org'], $this->userId);

        $notice = $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'organization_id' => (string) $foreign->id]));

        $this->assertSame('invalid_org', $notice);
        $this->assertSame(0, $this->countLeadsIn($this->workspaceId));
        $this->assertSame(0, $this->countLeadsIn($this->workspaceIdB));
    }

    public function testForeignContactIdIsRejected(): void
    {
        $foreign = $this->contactService()->createContact($this->workspaceIdB, ['first_name' => 'B', 'last_name' => 'Side'], $this->userId);

        $notice = $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'contact_id' => (string) $foreign->id]));

        $this->assertSame('invalid_contact', $notice);
        $this->assertSame(0, $this->countLeadsIn($this->workspaceId));
    }

    public function testPostedWorkspaceIdIsIgnored(): void
    {
        $notice = $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'Session Lead', 'workspace_id' => $this->workspaceIdB]));

        $this->assertSame('created', $notice);
        $this->assertSame(1, $this->countLeadsIn($this->workspaceId));
        $this->assertSame(0, $this->countLeadsIn($this->workspaceIdB));
    }

    public function testForgedNonceCreatesNothing(): void
    {
        try {
            $this->page('admin')->handle($this->user(), $this->workspaceId, ['op' => 'create', AdminGuard::NONCE_FIELD => 'forged', 'name' => 'X']);
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
        }
        $this->assertSame(0, $this->countLeadsIn($this->workspaceId));
    }

    public function testDeleteNonceCannotCreate(): void
    {
        try {
            $this->page('admin')->handle($this->user(), $this->workspaceId, ['op' => 'create', AdminGuard::NONCE_FIELD => 'ok-' . LeadsPage::ACTION_DELETE, 'name' => 'X']);
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
        }
        $this->assertSame(0, $this->countLeadsIn($this->workspaceId));
    }

    public function testViewOnlyCannotCreate(): void
    {
        try {
            $this->page('view_only')->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X']));
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
        }
        $this->assertSame(0, $this->countLeadsIn($this->workspaceId));
    }

    public function testSalesCannotDelete(): void
    {
        $lead = $this->leadService()->createLead($this->workspaceId, ['name' => 'Keep'], $this->userId);
        try {
            $this->page('sales')->handle($this->user(), $this->workspaceId, $this->form('delete', ['id' => (string) $lead->id]));
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
        }
        $this->assertNotNull($this->leadService()->getLead($this->workspaceId, (string) $lead->id));
    }

    public function testDeletingAnotherWorkspacesLeadIsNotFound(): void
    {
        $foreign = $this->leadService()->createLead($this->workspaceIdB, ['name' => 'Foreign'], $this->userId);

        $notice = $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('delete', ['id' => (string) $foreign->id]));

        $this->assertSame('not_found', $notice);
        $this->assertNotNull($this->leadService()->getLead($this->workspaceIdB, (string) $foreign->id));
    }

    public function testAdminDeletesOwnLead(): void
    {
        $lead = $this->leadService()->createLead($this->workspaceId, ['name' => 'Gone'], $this->userId);

        $this->assertSame('deleted', $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form('delete', ['id' => (string) $lead->id])));
        $this->assertNull($this->leadService()->getLead($this->workspaceId, (string) $lead->id));
    }

    public function testInvalidInputIsRejected(): void
    {
        $page = $this->page('admin');
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => ''])));
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'qualification_status' => 'converted'])));
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'website' => 'javascript:alert(1)'])));
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => 'X', 'email' => 'not-an-email'])));
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['name' => str_repeat('a', 256)])));
        $this->assertSame(0, $this->countLeadsIn($this->workspaceId));
    }

    public function testUnknownOperationIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->handle($this->user(), $this->workspaceId, ['op' => 'truncate', AdminGuard::NONCE_FIELD => 'ok-x']);
    }
}
