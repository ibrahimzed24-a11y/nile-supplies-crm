<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\OrganizationsPage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class OrganizationsAdminPageTest extends IntegrationTestCase
{
    private function adminPage(string $roleA = 'admin', ?string $roleB = null): OrganizationsPage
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
        return new OrganizationsPage(
            $this->orgService(),
            $guard,
            static fn (string $action): string => '<input type="hidden" name="_vendre_nonce" value="ok-' . $action . '">',
            'https://example.test/wp-admin/admin-post.php',
        );
    }

    private function adminUser(): User
    {
        return new User($this->userId, 'admin@test.test', '', 'Admin', 'admin', true, new \DateTimeImmutable());
    }

    /** @param array<string, mixed> $fields */
    private function form(string $op, array $fields = []): array
    {
        $action = $op === 'delete' ? OrganizationsPage::ACTION_DELETE : OrganizationsPage::ACTION_CREATE;
        return ['op' => $op, AdminGuard::NONCE_FIELD => 'ok-' . $action] + $fields;
    }

    private function orgCount(string $workspaceId): int
    {
        return $this->orgService()->countOrganizations($workspaceId);
    }

    public function testListEscapesAndShowsOnlyTheActiveWorkspace(): void
    {
        $this->orgService()->createOrganization($this->workspaceId, ['name' => '<script>alert(1)</script> Acme', 'website' => 'https://acme.test'], $this->userId);
        $this->orgService()->createOrganization($this->workspaceIdB, ['name' => 'Agency Only Org'], $this->userId);

        $html = $this->adminPage('admin', 'admin')->render($this->adminUser(), $this->workspaceId, []);

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Acme', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('Agency Only Org', $html);
        $this->assertStringContainsString('href="https://acme.test"', $html);
    }

    public function testViewOnlySeesNoCreateOrDeleteForms(): void
    {
        $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Read Only Org'], $this->userId);
        $html = $this->adminPage('view_only')->render($this->adminUser(), $this->workspaceId, []);

        $this->assertStringContainsString('Read Only Org', $html);
        $this->assertStringNotContainsString('name="op" value="create"', $html);
        $this->assertStringNotContainsString('name="op" value="delete"', $html);
    }

    public function testAdminFormsCarryTheirOwnNonce(): void
    {
        $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Nonce Org'], $this->userId);
        $html = $this->adminPage('admin')->render($this->adminUser(), $this->workspaceId, []);

        $this->assertStringContainsString('value="ok-' . OrganizationsPage::ACTION_CREATE . '"', $html);
        $this->assertStringContainsString('value="ok-' . OrganizationsPage::ACTION_DELETE . '"', $html);
    }

    public function testRenderForANonMemberWorkspaceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->adminPage('admin')->render($this->adminUser(), $this->workspaceIdB, []);
    }

    public function testUnknownNoticeIsNotEchoed(): void
    {
        $page = $this->adminPage('admin');
        $this->assertStringNotContainsString('<b>x</b>', $page->render($this->adminUser(), $this->workspaceId, ['vendre_notice' => '<b>x</b>']));
        $this->assertStringContainsString('Organization created.', $page->render($this->adminUser(), $this->workspaceId, ['vendre_notice' => 'created']));
    }

    public function testSearchTermIsEscaped(): void
    {
        $html = $this->adminPage('admin')->render($this->adminUser(), $this->workspaceId, ['s' => '"><img src=x onerror=alert(1)>']);
        $this->assertStringNotContainsString('<img src=x', $html);
    }

    public function testCreateWithForgedNonceCreatesNothing(): void
    {
        $before = $this->orgCount($this->workspaceId);
        try {
            $this->adminPage('admin')->handle($this->adminUser(), $this->workspaceId, ['op' => 'create', AdminGuard::NONCE_FIELD => 'forged', 'name' => 'CSRF Org']);
            $this->fail('Forged nonce was accepted.');
        } catch (AccessDeniedException) {
        }
        $this->assertSame($before, $this->orgCount($this->workspaceId));
    }

    public function testNonceForDeleteCannotBeReusedToCreate(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->adminPage('admin')->handle($this->adminUser(), $this->workspaceId, ['op' => 'create', AdminGuard::NONCE_FIELD => 'ok-' . OrganizationsPage::ACTION_DELETE, 'name' => 'X']);
    }

    public function testCreateIgnoresAPostedWorkspaceId(): void
    {
        $beforeA = $this->orgCount($this->workspaceId);
        $beforeB = $this->orgCount($this->workspaceIdB);
        $notice = $this->adminPage('admin', 'admin')->handle($this->adminUser(), $this->workspaceId, $this->form('create', ['name' => 'Posted Org', 'workspace_id' => $this->workspaceIdB]));

        $this->assertSame('created', $notice);
        $this->assertSame($beforeA + 1, $this->orgCount($this->workspaceId));
        $this->assertSame($beforeB, $this->orgCount($this->workspaceIdB));
    }

    public function testViewOnlyCannotCreate(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->adminPage('view_only')->handle($this->adminUser(), $this->workspaceId, $this->form('create', ['name' => 'Nope']));
    }

    public function testSalesCannotDelete(): void
    {
        $org = $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Keep Me'], $this->userId);
        try {
            $this->adminPage('sales')->handle($this->adminUser(), $this->workspaceId, $this->form('delete', ['id' => $org->id]));
            $this->fail('Sales deleted an organization.');
        } catch (AccessDeniedException) {
        }
        $this->assertNotNull($this->orgService()->getOrganization($this->workspaceId, (string) $org->id));
    }

    public function testDeletingAnotherWorkspacesOrganizationIsNotFound(): void
    {
        $other = $this->orgService()->createOrganization($this->workspaceIdB, ['name' => 'Agency Org'], $this->userId);
        $notice = $this->adminPage('admin')->handle($this->adminUser(), $this->workspaceId, $this->form('delete', ['id' => $other->id]));

        $this->assertSame('not_found', $notice);
        $this->assertNotNull($this->orgService()->getOrganization($this->workspaceIdB, (string) $other->id));
    }

    public function testAdminDeletesOwnOrganization(): void
    {
        $org = $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Delete Me'], $this->userId);
        $notice = $this->adminPage('admin')->handle($this->adminUser(), $this->workspaceId, $this->form('delete', ['id' => $org->id]));

        $this->assertSame('deleted', $notice);
        $this->assertNull($this->orgService()->getOrganization($this->workspaceId, (string) $org->id));
    }

    public function testInvalidInputIsRejected(): void
    {
        $page = $this->adminPage('admin');
        $before = $this->orgCount($this->workspaceId);
        $this->assertSame('invalid', $page->handle($this->adminUser(), $this->workspaceId, $this->form('create', ['name' => '   '])));
        $this->assertSame('invalid', $page->handle($this->adminUser(), $this->workspaceId, $this->form('create', ['name' => str_repeat('a', 256)])));
        $this->assertSame('invalid', $page->handle($this->adminUser(), $this->workspaceId, $this->form('create', ['name' => 'JS', 'website' => 'javascript://x.test/%0Aalert(1)'])));
        $this->assertSame('invalid', $page->handle($this->adminUser(), $this->workspaceId, $this->form('create', ['name' => 'Mail', 'business_email' => 'not-an-email'])));
        $this->assertSame($before, $this->orgCount($this->workspaceId));
    }

    public function testUnknownOperationIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->adminPage('admin')->handle($this->adminUser(), $this->workspaceId, ['op' => 'truncate', AdminGuard::NONCE_FIELD => 'ok-vendre_org_create']);
    }
}
