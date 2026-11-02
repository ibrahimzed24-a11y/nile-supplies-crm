<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\ContactsPage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class ContactsAdminPageTest extends IntegrationTestCase
{
    private function page(string $roleA = 'admin', ?string $roleB = null): ContactsPage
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
        return new ContactsPage(
            $this->contactService(),
            $this->orgService(),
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
        $action = $op === 'delete' ? ContactsPage::ACTION_DELETE : ContactsPage::ACTION_CREATE;
        return ['op' => $op, AdminGuard::NONCE_FIELD => 'ok-' . $action] + $fields;
    }

    private function countContacts(string $workspaceId): int
    {
        return $this->contactService()->countContacts($workspaceId);
    }

    public function testListEscapesAndShowsOnlyTheActiveWorkspace(): void
    {
        $this->contactService()->createContact($this->workspaceId, ['first_name' => '<script>alert(1)</script>', 'last_name' => 'Doe'], $this->userId);
        $this->contactService()->createContact($this->workspaceIdB, ['first_name' => 'Agency', 'last_name' => 'Only'], $this->userId);

        $html = $this->page('admin', 'admin')->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Doe', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('Agency Only', $html);
    }

    public function testOrganizationSelectListsOnlyThisWorkspace(): void
    {
        $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Own Org'], $this->userId);
        $this->orgService()->createOrganization($this->workspaceIdB, ['name' => 'Foreign Org'], $this->userId);

        $html = $this->page('admin', 'admin')->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('Own Org', $html);
        $this->assertStringNotContainsString('Foreign Org', $html);
    }

    public function testViewOnlySeesNoForms(): void
    {
        $this->contactService()->createContact($this->workspaceId, ['first_name' => 'Read', 'last_name' => 'Only'], $this->userId);
        $html = $this->page('view_only')->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('Read Only', $html);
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
        $page = $this->page('admin');
        $this->assertStringNotContainsString('<b>x</b>', $page->render($this->user(), $this->workspaceId, ['vendre_notice' => '<b>x</b>']));
        $this->assertStringContainsString('Contact created.', $page->render($this->user(), $this->workspaceId, ['vendre_notice' => 'created']));
    }

    public function testCreateInTheSessionWorkspace(): void
    {
        $org = $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Own Org'], $this->userId);
        $notice = $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form('create', [
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'organization_id' => (string) $org->id, 'email' => 'ada@test.test',
        ]));

        $this->assertSame('created', $notice);
        $this->assertSame(1, $this->countContacts($this->workspaceId));
    }

    public function testForeignOrganizationIdIsRejected(): void
    {
        $foreign = $this->orgService()->createOrganization($this->workspaceIdB, ['name' => 'Foreign Org'], $this->userId);

        $notice = $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('create', [
            'first_name' => 'Eve', 'last_name' => 'Cross', 'organization_id' => (string) $foreign->id,
        ]));

        $this->assertSame('invalid_org', $notice);
        $this->assertSame(0, $this->countContacts($this->workspaceId));
        $this->assertSame(0, $this->countContacts($this->workspaceIdB));
    }

    public function testUnknownOrganizationIdIsRejected(): void
    {
        $notice = $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form('create', [
            'first_name' => 'No', 'last_name' => 'Org', 'organization_id' => 'does-not-exist',
        ]));

        $this->assertSame('invalid_org', $notice);
        $this->assertSame(0, $this->countContacts($this->workspaceId));
    }

    public function testPostedWorkspaceIdIsIgnored(): void
    {
        $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('create', [
            'first_name' => 'Ws', 'last_name' => 'Forge', 'workspace_id' => $this->workspaceIdB,
        ]));

        $this->assertSame(1, $this->countContacts($this->workspaceId));
        $this->assertSame(0, $this->countContacts($this->workspaceIdB));
    }

    public function testForgedNonceCreatesNothing(): void
    {
        try {
            $this->page('admin')->handle($this->user(), $this->workspaceId, ['op' => 'create', AdminGuard::NONCE_FIELD => 'forged', 'first_name' => 'A', 'last_name' => 'B']);
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
        }
        $this->assertSame(0, $this->countContacts($this->workspaceId));
    }

    public function testDeleteNonceCannotCreate(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->handle($this->user(), $this->workspaceId, ['op' => 'create', AdminGuard::NONCE_FIELD => 'ok-' . ContactsPage::ACTION_DELETE, 'first_name' => 'A', 'last_name' => 'B']);
    }

    public function testViewOnlyCannotCreate(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('view_only')->handle($this->user(), $this->workspaceId, $this->form('create', ['first_name' => 'A', 'last_name' => 'B']));
    }

    public function testSalesCannotDelete(): void
    {
        $c = $this->contactService()->createContact($this->workspaceId, ['first_name' => 'Keep', 'last_name' => 'Me'], $this->userId);
        try {
            $this->page('sales')->handle($this->user(), $this->workspaceId, $this->form('delete', ['id' => (string) $c->id]));
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
        }
        $this->assertSame(1, $this->countContacts($this->workspaceId));
    }

    public function testDeleteOfAnotherWorkspacesContactIsNotFound(): void
    {
        $c = $this->contactService()->createContact($this->workspaceIdB, ['first_name' => 'Other', 'last_name' => 'Ws'], $this->userId);

        $notice = $this->page('admin', 'admin')->handle($this->user(), $this->workspaceId, $this->form('delete', ['id' => (string) $c->id]));

        $this->assertSame('not_found', $notice);
        $this->assertSame(1, $this->countContacts($this->workspaceIdB));
    }

    public function testDeleteInOwnWorkspace(): void
    {
        $c = $this->contactService()->createContact($this->workspaceId, ['first_name' => 'Gone', 'last_name' => 'Soon'], $this->userId);

        $notice = $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form('delete', ['id' => (string) $c->id]));

        $this->assertSame('deleted', $notice);
        $this->assertSame(0, $this->countContacts($this->workspaceId));
    }

    public function testInvalidInputIsRejected(): void
    {
        $page = $this->page('admin');
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['first_name' => '', 'last_name' => 'B'])));
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['first_name' => 'A', 'last_name' => 'B', 'email' => 'not-an-email'])));
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['first_name' => 'A', 'last_name' => 'B', 'linkedin_url' => 'javascript:alert(1)'])));
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['first_name' => str_repeat('a', 101), 'last_name' => 'B'])));
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form('create', ['first_name' => ['x'], 'last_name' => 'B'])));
        $this->assertSame(0, $this->countContacts($this->workspaceId));
    }

    public function testUnknownOperationIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->handle($this->user(), $this->workspaceId, ['op' => 'drop', AdminGuard::NONCE_FIELD => 'ok-x']);
    }
}
