<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\ActivityService;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ActivityRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\ActivitiesPage;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class ActivitiesAdminPageTest extends IntegrationTestCase
{
    private function activityService(): ActivityService
    {
        return new ActivityService(new ActivityRepository($this->db), new AuditLogRepository($this->db));
    }

    private function activitiesPage(string $roleA = 'admin', ?string $roleB = null): ActivitiesPage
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
        return new ActivitiesPage(
            $this->activityService(),
            $this->orgService(),
            $this->contactService(),
            $this->leadService(),
            $this->dealService(),
            $guard,
            static fn (string $action): string => '<input type="hidden" name="_vendre_nonce" value="ok-' . $action . '">',
            'https://example.test/wp-admin/admin-post.php',
        );
    }

    private function actingUser(): User
    {
        return new User($this->userId, 'admin@test.test', '', 'Admin', 'admin', true, new \DateTimeImmutable());
    }

    private function addContact(string $workspaceId, string $id, string $first): string
    {
        $this->db->execute(
            'INSERT INTO `contacts` (`id`, `workspace_id`, `first_name`, `last_name`, `created_by`) VALUES (?, ?, ?, ?, ?)',
            [$id, $workspaceId, $first, 'Person', $this->userId]
        );
        return $id;
    }

    private function addDeal(string $workspaceId, string $stageId, string $name): string
    {
        $this->db->execute('INSERT INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`) VALUES (?, ?, ?, ?)', [$stageId, $workspaceId, 'Stage', $stageId]);
        return (string) $this->dealService()->createDeal($workspaceId, ['name' => $name, 'pipeline_stage_id' => $stageId], $this->userId)->id;
    }

    /** @param array<string, mixed> $fields */
    private function create(array $fields): array
    {
        // The fields under test win over the defaults.
        return $fields + ['op' => 'create', AdminGuard::NONCE_FIELD => 'ok-' . ActivitiesPage::ACTION_CREATE, 'activity_type' => 'call'];
    }

    private function remove(string $id): array
    {
        return ['op' => 'delete', AdminGuard::NONCE_FIELD => 'ok-' . ActivitiesPage::ACTION_DELETE, 'id' => $id];
    }

    private function activityRows(string $workspaceId): int
    {
        $row = $this->db->queryFirst('SELECT COUNT(*) AS n FROM `activities` WHERE `workspace_id` = ?', [$workspaceId]);
        return (int) ($row['n'] ?? 0);
    }

    private function logged(string $workspaceId, string $relatedType, string $relatedId, string $notes): string
    {
        return (string) $this->activityService()->createActivity($workspaceId, [
            'activity_type' => 'note', 'related_type' => $relatedType, 'related_id' => $relatedId, 'notes' => $notes,
        ], $this->userId)->id;
    }

    public function testListEscapesAndShowsOnlyTheActiveWorkspace(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', '<b>Ann</b>');
        $theirs = $this->addContact($this->workspaceIdB, 'ct-b', 'AgencyPerson');
        $this->logged($this->workspaceId, 'contact', $mine, '<script>alert(1)</script> note');
        $this->logged($this->workspaceIdB, 'contact', $theirs, 'Agency secret note');

        $html = $this->activitiesPage('admin', 'admin')->render($this->actingUser(), $this->workspaceId, []);

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; note', $html);
        $this->assertStringContainsString('&lt;b&gt;Ann&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('Agency secret note', $html);
        $this->assertStringNotContainsString('AgencyPerson', $html);
        $this->assertStringNotContainsString('ct-b', $html);
    }

    public function testViewOnlySeesNoFormsAndCannotCreate(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $this->logged($this->workspaceId, 'contact', $mine, 'seen');
        $html = $this->activitiesPage('view_only')->render($this->actingUser(), $this->workspaceId, []);
        $this->assertStringContainsString('seen', $html);
        $this->assertStringNotContainsString(ActivitiesPage::ACTION_CREATE, $html);
        $this->assertStringNotContainsString(ActivitiesPage::ACTION_DELETE, $html);

        $this->expectException(AccessDeniedException::class);
        $this->activitiesPage('view_only')->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'contact:' . $mine]));
    }

    public function testNonMemberIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->activitiesPage('admin')->render($this->actingUser(), $this->workspaceIdB, []);
    }

    public function testCreateOnOwnRecordUsesActingUserAndSessionWorkspace(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $deal = $this->addDeal($this->workspaceId, 'st-a', 'Deal A');

        $code = $this->activitiesPage('sales', 'admin')->handle($this->actingUser(), $this->workspaceId, $this->create([
            'related' => 'contact:' . $mine,
            'date_time' => '2026-11-02T09:30',
            'outcome' => 'Reached',
            'owner_id' => 'someone-else',
            'created_by' => 'someone-else',
            'workspace_id' => $this->workspaceIdB,
        ]));
        $this->assertSame('created', $code);
        $this->assertSame('created', $this->activitiesPage('admin')->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'deal:' . $deal])));

        $this->assertSame(2, $this->activityRows($this->workspaceId));
        $this->assertSame(0, $this->activityRows($this->workspaceIdB));
        $row = $this->db->queryFirst('SELECT * FROM `activities` WHERE `related_id` = ?', [$mine]);
        $this->assertSame($this->userId, $row['owner_id']);
        $this->assertSame($this->userId, $row['created_by']);
        $this->assertSame('2026-11-02 09:30:00', $row['date_time']);
    }

    public function testForeignRelatedRecordIsRefusedByTheScreen(): void
    {
        $theirs = $this->addContact($this->workspaceIdB, 'ct-b', 'Agency');
        $code = $this->activitiesPage('admin', 'admin')->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'contact:' . $theirs]));
        $this->assertSame('invalid_related', $code);
        $this->assertSame(0, $this->activityRows($this->workspaceId));
        $this->assertSame(0, $this->activityRows($this->workspaceIdB));
    }

    public function testForeignOrMissingRelatedRecordIsRefusedByTheService(): void
    {
        $theirs = $this->addContact($this->workspaceIdB, 'ct-b', 'Agency');
        foreach ([$theirs, 'does-not-exist'] as $relatedId) {
            try {
                $this->activityService()->createActivity($this->workspaceId, [
                    'activity_type' => 'call', 'related_type' => 'contact', 'related_id' => $relatedId,
                ], $this->userId);
                $this->fail('A foreign or missing related record was accepted.');
            } catch (CrossWorkspaceAccessException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, $this->activityRows($this->workspaceId));
    }

    public function testServiceIgnoresPostedOwnerAndAuthor(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $activity = $this->activityService()->createActivity($this->workspaceId, [
            'activity_type' => 'call', 'related_type' => 'contact', 'related_id' => $mine,
            'owner_id' => 'someone-else', 'created_by' => 'someone-else',
        ], $this->userId);
        $this->assertSame($this->userId, $activity->ownerId);
        $this->assertSame($this->userId, $activity->createdBy);
    }

    public function testUnknownRelatedTypeIsRefused(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $page = $this->activitiesPage('admin');
        $this->assertSame('invalid_related', $page->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'user:' . $this->userId])));
        $this->assertSame('invalid_related', $page->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => $mine])));
        $this->expectException(\InvalidArgumentException::class);
        $this->activityService()->createActivity($this->workspaceId, ['activity_type' => 'call', 'related_type' => 'workspace', 'related_id' => $this->workspaceId], $this->userId);
    }

    public function testInvalidInputIsRefused(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $page = $this->activitiesPage('admin');
        $this->assertSame('invalid', $page->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'contact:' . $mine, 'activity_type' => 'party'])));
        $this->assertSame('invalid', $page->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'contact:' . $mine, 'date_time' => '2026-02-30T10:00'])));
        $this->assertSame('invalid', $page->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'contact:' . $mine, 'date_time' => 'tomorrow'])));
        $this->assertSame('invalid', $page->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'contact:' . $mine, 'notes' => str_repeat('x', 2001)])));
        $this->assertSame(0, $this->activityRows($this->workspaceId));
    }

    public function testForgedNonceIsDenied(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $this->expectException(AccessDeniedException::class);
        $this->activitiesPage('admin')->handle($this->actingUser(), $this->workspaceId, ['op' => 'create', AdminGuard::NONCE_FIELD => 'forged', 'activity_type' => 'call', 'related' => 'contact:' . $mine]);
    }

    public function testDeleteNonceCannotCreate(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $this->expectException(AccessDeniedException::class);
        $this->activitiesPage('admin')->handle($this->actingUser(), $this->workspaceId, ['op' => 'create', AdminGuard::NONCE_FIELD => 'ok-' . ActivitiesPage::ACTION_DELETE, 'activity_type' => 'call', 'related' => 'contact:' . $mine]);
    }

    public function testSalesCannotDelete(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $id = $this->logged($this->workspaceId, 'contact', $mine, 'keep');
        try {
            $this->activitiesPage('sales')->handle($this->actingUser(), $this->workspaceId, $this->remove($id));
            $this->fail('Sales deleted an activity.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, $this->activityRows($this->workspaceId));
    }

    public function testForeignActivityCannotBeDeleted(): void
    {
        $theirs = $this->addContact($this->workspaceIdB, 'ct-b', 'Agency');
        $id = $this->logged($this->workspaceIdB, 'contact', $theirs, 'theirs');
        $code = $this->activitiesPage('admin', 'admin')->handle($this->actingUser(), $this->workspaceId, $this->remove($id));
        $this->assertSame('not_found', $code);
        $this->assertSame(1, $this->activityRows($this->workspaceIdB));
    }

    public function testAdminDeletesOwnActivity(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $id = $this->logged($this->workspaceId, 'contact', $mine, 'gone');
        $this->assertSame('deleted', $this->activitiesPage('admin')->handle($this->actingUser(), $this->workspaceId, $this->remove($id)));
        $this->assertSame(0, $this->activityRows($this->workspaceId));
    }

    public function testUnknownOperationIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->activitiesPage('admin')->handle($this->actingUser(), $this->workspaceId, ['op' => 'purge', AdminGuard::NONCE_FIELD => 'ok-' . ActivitiesPage::ACTION_DELETE]);
    }
}
