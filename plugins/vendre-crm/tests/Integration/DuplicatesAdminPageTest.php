<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\DuplicateDetectionService;
use Vendre\Crm\Application\Services\DuplicateMergeService;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ContactRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\DuplicateMatchRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\OrganizationRepository;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\DuplicatesPage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class DuplicatesAdminPageTest extends IntegrationTestCase
{
    private function page(string $roleA = 'admin'): DuplicatesPage
    {
        $perms = new FakePermissionRepository([
            FakePermissionRepository::workspace($this->workspaceId, 'VENDRE Sales'),
            FakePermissionRepository::workspace($this->workspaceIdB, 'Agency Sales'),
        ], [$this->workspaceId => $roleA]);
        $guard = new AdminGuard($perms, static fn (string $nonce, string $action): bool => $nonce === 'ok-' . $action);
        $service = new DuplicateMergeService(
            $this->db,
            new AuditLogRepository($this->db),
            new DuplicateDetectionService(new OrganizationRepository($this->db), new ContactRepository($this->db), new DuplicateMatchRepository($this->db))
        );
        return new DuplicatesPage(
            $service,
            $guard,
            static fn (string $action): string => '<input type="hidden" name="_vendre_nonce" value="ok-' . $action . '">',
            'https://example.test/wp-admin/admin-post.php'
        );
    }

    private function user(): User
    {
        return new User($this->userId, 'admin@test.test', '', 'Admin', 'admin', true, new \DateTimeImmutable());
    }

    private function contact(string $workspaceId, string $first, string $last, array $extra = []): string
    {
        return (string) $this->contactService()->createContact($workspaceId, ['first_name' => $first, 'last_name' => $last] + $extra, $this->userId)->id;
    }

    private function contactExists(string $id): bool
    {
        return $this->db->queryFirst('SELECT 1 AS x FROM `contacts` WHERE `id` = ?', [$id]) !== null;
    }

    /** @return array<string, string> */
    private function form(string $survivor, string $merged, array $extra = []): array
    {
        return ['op' => 'merge', 'type' => 'contact', 'survivor_id' => $survivor, 'merged_id' => $merged, AdminGuard::NONCE_FIELD => 'ok-' . DuplicatesPage::ACTION_MERGE] + $extra;
    }

    public function testAdminSeesMergeFormsAndOnlyThisWorkspace(): void
    {
        $this->contact($this->workspaceId, 'Ann', '<b>Lee</b>', ['email' => 'dup@example.test']);
        $this->contact($this->workspaceId, 'Ann', 'Two', ['email' => 'dup@example.test']);
        $this->contact($this->workspaceIdB, 'Agency', 'Only', ['email' => 'dup@example.test']);
        $this->contact($this->workspaceIdB, 'Agency', 'Twin', ['email' => 'dup@example.test']);

        $html = $this->page('admin')->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('name="op" value="merge"', $html);
        $this->assertStringContainsString('&lt;b&gt;Lee&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>Lee</b>', $html);
        $this->assertStringNotContainsString('Agency', $html);
    }

    public function testViewOnlyAndManagerSeeTheListWithoutMergeForms(): void
    {
        $this->contact($this->workspaceId, 'Ann', 'One', ['email' => 'dup@example.test']);
        $this->contact($this->workspaceId, 'Ann', 'Two', ['email' => 'dup@example.test']);

        foreach (['view_only', 'manager', 'sales'] as $role) {
            $html = $this->page($role)->render($this->user(), $this->workspaceId, []);
            $this->assertStringContainsString('Ann One', $html, $role);
            $this->assertStringNotContainsString('name="op" value="merge"', $html, $role);
            $this->assertStringNotContainsString('_vendre_nonce', $html, $role);
        }
    }

    public function testRenderForAWorkspaceTheUserDoesNotBelongToIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->render($this->user(), $this->workspaceIdB, []);
    }

    public function testMergeNeedsItsOwnNonceAction(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'One');
        $drop = $this->contact($this->workspaceId, 'Ann', 'One');
        foreach ([null, 'ok-vendre_contact_delete', 'ok-' . DuplicatesPage::ACTION_MERGE . 'x'] as $nonce) {
            $post = $this->form($keep, $drop);
            if ($nonce === null) {
                unset($post[AdminGuard::NONCE_FIELD]);
            } else {
                $post[AdminGuard::NONCE_FIELD] = $nonce;
            }
            try {
                $this->page('admin')->handle($this->user(), $this->workspaceId, $post);
                $this->fail('A merge ran without the merge nonce.');
            } catch (AccessDeniedException) {
                $this->assertTrue($this->contactExists($drop));
            }
        }
    }

    public function testViewOnlyAndManagerCannotPostAMerge(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'One');
        $drop = $this->contact($this->workspaceId, 'Ann', 'One');
        foreach (['view_only', 'sales', 'manager'] as $role) {
            try {
                $this->page($role)->handle($this->user(), $this->workspaceId, $this->form($keep, $drop));
                $this->fail($role . ' merged through the page');
            } catch (AccessDeniedException) {
                $this->assertTrue($this->contactExists($drop), $role);
            }
        }
    }

    public function testMergeUsesTheSessionWorkspaceNotAFormField(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'One', ['phone' => '+20 5']);
        $drop = $this->contact($this->workspaceId, 'Ann', 'One');
        $foreignKeep = $this->contact($this->workspaceIdB, 'Zed', 'One');
        $foreignDrop = $this->contact($this->workspaceIdB, 'Zed', 'One');

        $notice = $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form($keep, $drop, ['workspace_id' => $this->workspaceIdB]));

        $this->assertSame('merged', $notice);
        $this->assertFalse($this->contactExists($drop));
        $this->assertTrue($this->contactExists($foreignKeep));
        $this->assertTrue($this->contactExists($foreignDrop));
    }

    public function testCrossWorkspaceIdsGiveNotFoundAndChangeNothing(): void
    {
        $own = $this->contact($this->workspaceId, 'Ann', 'One');
        $foreign = $this->contact($this->workspaceIdB, 'Zed', 'One');

        $this->assertSame('not_found', $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form($own, $foreign)));
        $this->assertSame('not_found', $this->page('admin')->handle($this->user(), $this->workspaceId, $this->form($foreign, $own)));
        $this->assertTrue($this->contactExists($own));
        $this->assertTrue($this->contactExists($foreign));
    }

    public function testRepeatedPostSameRecordAndBadTypeGiveNotices(): void
    {
        $keep = $this->contact($this->workspaceId, 'Ann', 'One');
        $drop = $this->contact($this->workspaceId, 'Ann', 'One');
        $page = $this->page('admin');

        $this->assertSame('merged', $page->handle($this->user(), $this->workspaceId, $this->form($keep, $drop)));
        $this->assertSame('not_found', $page->handle($this->user(), $this->workspaceId, $this->form($keep, $drop)));
        $this->assertSame('same_record', $page->handle($this->user(), $this->workspaceId, $this->form($keep, $keep)));
        $this->assertSame('invalid', $page->handle($this->user(), $this->workspaceId, $this->form($keep, $drop, ['type' => 'deal'])));
        $this->assertTrue($this->contactExists($keep));
    }

    public function testUnknownOperationIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->handle($this->user(), $this->workspaceId, ['op' => 'delete', AdminGuard::NONCE_FIELD => 'ok-' . DuplicatesPage::ACTION_MERGE]);
    }
}
