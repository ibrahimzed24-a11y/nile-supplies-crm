<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\ResearchService;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ResearchRecordRepository;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\ResearchPage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class ResearchAdminPageTest extends IntegrationTestCase
{
    private function researchService(): ResearchService
    {
        return new ResearchService(new ResearchRecordRepository($this->db), new AuditLogRepository($this->db));
    }

    private function researchPage(string $roleA = 'admin', ?string $roleB = null): ResearchPage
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
        return new ResearchPage(
            $this->researchService(),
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

    private function addRawResearch(string $workspaceId, string $id, string $contactId, string $source, ?string $url = null): string
    {
        $this->db->execute(
            'INSERT INTO `research_records` (`id`, `workspace_id`, `related_type`, `related_id`, `source`, `reference_url`, `verification_status`) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$id, $workspaceId, 'contact', $contactId, $source, $url, 'researched']
        );
        return $id;
    }

    /** @param array<string, mixed> $fields the fields under test win over the defaults */
    private function create(array $fields): array
    {
        return $fields + ['op' => 'create', AdminGuard::NONCE_FIELD => 'ok-' . ResearchPage::ACTION_CREATE, 'source' => 'Company website'];
    }

    private function remove(string $id): array
    {
        return ['op' => 'delete', AdminGuard::NONCE_FIELD => 'ok-' . ResearchPage::ACTION_DELETE, 'id' => $id];
    }

    private function researchRows(string $workspaceId): int
    {
        $row = $this->db->queryFirst('SELECT COUNT(*) AS n FROM `research_records` WHERE `workspace_id` = ?', [$workspaceId]);
        return (int) ($row['n'] ?? 0);
    }

    /** @param array<string, mixed> $extra */
    private function serviceCreate(string $workspaceId, string $relatedId, array $extra = []): string
    {
        return (string) $this->researchService()->createResearch($workspaceId, $extra + [
            'related_type' => 'contact', 'related_id' => $relatedId, 'source' => 'Registry',
        ], $this->userId)->id;
    }

    public function testListEscapesLinksOnlyWebUrlsAndShowsOnlyTheActiveWorkspace(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', '<b>Ann</b>');
        $theirs = $this->addContact($this->workspaceIdB, 'ct-b', 'AgencyPerson');
        $this->addRawResearch($this->workspaceId, 'rr-1', $mine, '<script>alert(1)</script> source', 'https://example.com/a?x=1&y=2');
        $this->addRawResearch($this->workspaceId, 'rr-2', $mine, 'Legacy row', 'javascript:alert(2)');
        $this->addRawResearch($this->workspaceIdB, 'rr-3', $theirs, 'Agency secret source');

        $html = $this->researchPage('admin', 'admin')->render($this->actingUser(), $this->workspaceId, []);

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; source', $html);
        $this->assertStringContainsString('&lt;b&gt;Ann&lt;/b&gt;', $html);
        $this->assertStringContainsString('href="https://example.com/a?x=1&amp;y=2"', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('Agency secret source', $html);
        $this->assertStringNotContainsString('AgencyPerson', $html);
    }

    public function testViewOnlySeesNoFormsAndCannotCreate(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $this->addRawResearch($this->workspaceId, 'rr-1', $mine, 'Seen source');
        $html = $this->researchPage('view_only')->render($this->actingUser(), $this->workspaceId, []);
        $this->assertStringContainsString('Seen source', $html);
        $this->assertStringNotContainsString(ResearchPage::ACTION_CREATE, $html);
        $this->assertStringNotContainsString(ResearchPage::ACTION_DELETE, $html);

        $this->expectException(AccessDeniedException::class);
        $this->researchPage('view_only')->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'contact:' . $mine]));
    }

    public function testNonMemberIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->researchPage('admin')->render($this->actingUser(), $this->workspaceIdB, []);
    }

    public function testCreateOnOwnRecordUsesActingUserAndSessionWorkspace(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $code = $this->researchPage('sales', 'admin')->handle($this->actingUser(), $this->workspaceId, $this->create([
            'related' => 'contact:' . $mine,
            'reference_url' => 'https://example.com/profile',
            'date_researched' => '2026-11-01',
            'verification_status' => 'partially_verified',
            'confidence_level' => '70',
            'next_verification_date' => '2027-02-01',
            'created_by' => 'someone-else',
            'reviewer_id' => 'someone-else',
            'workspace_id' => $this->workspaceIdB,
        ]));
        $this->assertSame('created', $code);
        $this->assertSame(1, $this->researchRows($this->workspaceId));
        $this->assertSame(0, $this->researchRows($this->workspaceIdB));
        $row = $this->db->queryFirst('SELECT * FROM `research_records` WHERE `related_id` = ?', [$mine]);
        $this->assertSame($this->userId, $row['created_by']);
        $this->assertNull($row['reviewer_id']);
        $this->assertSame('70', (string) $row['confidence_level']);
        $this->assertSame('2027-02-01', $row['next_verification_date']);
    }

    public function testForeignRelatedRecordIsRefusedByTheScreen(): void
    {
        $theirs = $this->addContact($this->workspaceIdB, 'ct-b', 'Agency');
        $code = $this->researchPage('admin', 'admin')->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'contact:' . $theirs]));
        $this->assertSame('invalid_related', $code);
        $this->assertSame(0, $this->researchRows($this->workspaceId));
        $this->assertSame(0, $this->researchRows($this->workspaceIdB));
    }

    public function testForeignOrMissingRelatedRecordIsRefusedByTheService(): void
    {
        $theirs = $this->addContact($this->workspaceIdB, 'ct-b', 'Agency');
        foreach ([$theirs, 'does-not-exist'] as $relatedId) {
            try {
                $this->serviceCreate($this->workspaceId, $relatedId);
                $this->fail('A foreign or missing related record was accepted.');
            } catch (CrossWorkspaceAccessException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, $this->researchRows($this->workspaceId));
    }

    public function testServiceIgnoresPostedAuthorAndChecksTheReviewer(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $record = $this->researchService()->createResearch($this->workspaceId, [
            'related_type' => 'contact', 'related_id' => $mine, 'source' => 'Registry',
            'created_by' => 'someone-else', 'reviewer_id' => $this->userId,
        ], $this->userId);
        $this->assertSame($this->userId, $record->createdBy);
        $this->assertSame($this->userId, $record->reviewerId);

        try {
            $this->serviceCreate($this->workspaceId, $mine, ['reviewer_id' => 'not-a-member']);
            $this->fail('A reviewer who is not a member was accepted.');
        } catch (InvalidRelationshipException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, $this->researchRows($this->workspaceId));
    }

    public function testUnknownRelatedTypeIsRefused(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $page = $this->researchPage('admin');
        $this->assertSame('invalid_related', $page->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => 'user:' . $this->userId])));
        $this->assertSame('invalid_related', $page->handle($this->actingUser(), $this->workspaceId, $this->create(['related' => $mine])));
        $this->expectException(\InvalidArgumentException::class);
        $this->researchService()->createResearch($this->workspaceId, ['related_type' => 'workspace', 'related_id' => $this->workspaceId, 'source' => 'x'], $this->userId);
    }

    public function testInvalidInputIsRefused(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $page = $this->researchPage('admin');
        $bad = [
            ['source' => ''],
            ['verification_status' => 'certain'],
            ['reference_url' => 'javascript:alert(1)'],
            ['reference_url' => 'ftp://example.com/file'],
            ['date_researched' => '2026-02-30'],
            ['next_verification_date' => 'tomorrow'],
            ['confidence_level' => '101'],
            ['confidence_level' => 'high'],
            ['evidence' => str_repeat('x', 2001)],
        ];
        foreach ($bad as $fields) {
            $this->assertSame('invalid', $page->handle($this->actingUser(), $this->workspaceId, $this->create($fields + ['related' => 'contact:' . $mine])), (string) json_encode($fields));
        }
        $this->assertSame(0, $this->researchRows($this->workspaceId));
    }

    public function testForgedNonceIsDenied(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $this->expectException(AccessDeniedException::class);
        $this->researchPage('admin')->handle($this->actingUser(), $this->workspaceId, $this->create([AdminGuard::NONCE_FIELD => 'forged', 'related' => 'contact:' . $mine]));
    }

    public function testDeleteNonceCannotCreate(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $this->expectException(AccessDeniedException::class);
        $this->researchPage('admin')->handle($this->actingUser(), $this->workspaceId, $this->create([AdminGuard::NONCE_FIELD => 'ok-' . ResearchPage::ACTION_DELETE, 'related' => 'contact:' . $mine]));
    }

    public function testSalesCannotDelete(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $id = $this->serviceCreate($this->workspaceId, $mine);
        try {
            $this->researchPage('sales')->handle($this->actingUser(), $this->workspaceId, $this->remove($id));
            $this->fail('Sales deleted a research record.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, $this->researchRows($this->workspaceId));
    }

    public function testForeignRecordCannotBeDeleted(): void
    {
        $theirs = $this->addContact($this->workspaceIdB, 'ct-b', 'Agency');
        $id = $this->serviceCreate($this->workspaceIdB, $theirs);
        $code = $this->researchPage('admin', 'admin')->handle($this->actingUser(), $this->workspaceId, $this->remove($id));
        $this->assertSame('not_found', $code);
        $this->assertSame(1, $this->researchRows($this->workspaceIdB));
    }

    public function testAdminDeletesOwnRecord(): void
    {
        $mine = $this->addContact($this->workspaceId, 'ct-a', 'Ann');
        $id = $this->serviceCreate($this->workspaceId, $mine);
        $this->assertSame('deleted', $this->researchPage('admin')->handle($this->actingUser(), $this->workspaceId, $this->remove($id)));
        $this->assertSame(0, $this->researchRows($this->workspaceId));
    }

    public function testUnknownOperationIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->researchPage('admin')->handle($this->actingUser(), $this->workspaceId, ['op' => 'purge', AdminGuard::NONCE_FIELD => 'ok-' . ResearchPage::ACTION_DELETE]);
    }
}
