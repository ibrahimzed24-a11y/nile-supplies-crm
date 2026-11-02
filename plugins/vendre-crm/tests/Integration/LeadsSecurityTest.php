<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\InvalidRelationshipException;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\LeadsPage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

/**
 * Leads security gate: owner assignment, relationships and direct service-layer
 * access, on top of the screen tests in LeadsAdminPageTest.
 */
final class LeadsSecurityTest extends IntegrationTestCase
{
    private string $outsiderId = 'user-outsider';

    protected function setUp(): void
    {
        parent::setUp();
        // A real user who is not a member of any workspace.
        $this->db->execute(
            'INSERT INTO `users` (`id`, `email`, `password_hash`, `name`, `role`, `is_active`) VALUES (?, ?, ?, ?, ?, 1)',
            [$this->outsiderId, 'outsider@vendre.test', 'x', 'Outsider', 'sales']
        );
    }

    private function page(): LeadsPage
    {
        $perms = new FakePermissionRepository([
            FakePermissionRepository::workspace($this->workspaceId, 'VENDRE Sales'),
            FakePermissionRepository::workspace($this->workspaceIdB, 'Agency Sales'),
        ], [$this->workspaceId => 'admin']);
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
    private function createForm(array $fields): array
    {
        return ['op' => 'create', AdminGuard::NONCE_FIELD => 'ok-' . LeadsPage::ACTION_CREATE] + $fields;
    }

    private function orgId(string $workspaceId, string $name): string
    {
        return (string) $this->orgService()->createOrganization($workspaceId, ['name' => $name], $this->userId)->id;
    }

    private function contactId(string $workspaceId, ?string $orgId, string $first): string
    {
        $raw = ['first_name' => $first, 'last_name' => 'Test'];
        if ($orgId !== null) {
            $raw['organization_id'] = $orgId;
        }
        return (string) $this->contactService()->createContact($workspaceId, $raw, $this->userId)->id;
    }

    private function leadsIn(string $workspaceId): int
    {
        return $this->leadService()->countLeads($workspaceId);
    }

    // Owner assignment, service layer.

    public function testServiceIgnoresOwnerAndAuthorFromInput(): void
    {
        $lead = $this->leadService()->createLead($this->workspaceId, [
            'name' => 'Owned',
            'owner_id' => $this->outsiderId,
            'created_by' => $this->outsiderId,
            'updated_by' => $this->outsiderId,
        ], $this->userId);

        $this->assertSame($this->userId, $lead->ownerId);
        $this->assertSame($this->userId, $lead->createdBy);
        $this->assertSame($this->userId, $lead->updatedBy);
    }

    public function testServiceUpdateCannotReassignOwner(): void
    {
        $lead = $this->leadService()->createLead($this->workspaceId, ['name' => 'Mine'], $this->userId);

        $this->leadService()->updateLead($this->workspaceId, (string) $lead->id, ['name' => 'Mine 2', 'owner_id' => $this->outsiderId, 'created_by' => $this->outsiderId], $this->userId);

        $after = $this->leadService()->getLead($this->workspaceId, (string) $lead->id);
        $this->assertNotNull($after);
        $this->assertSame('Mine 2', $after->name);
        $this->assertSame($this->userId, $after->ownerId);
        $this->assertSame($this->userId, $after->createdBy);
    }

    // Relationships, service layer.

    public function testServiceRejectsForeignOrganization(): void
    {
        $foreignOrg = $this->orgId($this->workspaceIdB, 'Foreign Org');

        $this->expectException(CrossWorkspaceAccessException::class);
        try {
            $this->leadService()->createLead($this->workspaceId, ['name' => 'X', 'organization_id' => $foreignOrg], $this->userId);
        } finally {
            $this->assertSame(0, $this->leadsIn($this->workspaceId));
        }
    }

    public function testServiceRejectsForeignContact(): void
    {
        $foreignContact = $this->contactId($this->workspaceIdB, null, 'Foreign');

        $this->expectException(CrossWorkspaceAccessException::class);
        try {
            $this->leadService()->createLead($this->workspaceId, ['name' => 'X', 'contact_id' => $foreignContact], $this->userId);
        } finally {
            $this->assertSame(0, $this->leadsIn($this->workspaceId));
        }
    }

    public function testServiceRejectsContactFromAnotherOrganization(): void
    {
        $orgX = $this->orgId($this->workspaceId, 'Org X');
        $orgY = $this->orgId($this->workspaceId, 'Org Y');
        $contactOfX = $this->contactId($this->workspaceId, $orgX, 'Xavier');

        $this->expectException(InvalidRelationshipException::class);
        try {
            $this->leadService()->createLead($this->workspaceId, ['name' => 'X', 'organization_id' => $orgY, 'contact_id' => $contactOfX], $this->userId);
        } finally {
            $this->assertSame(0, $this->leadsIn($this->workspaceId));
        }
    }

    public function testServiceUpdateCannotLinkContactFromAnotherOrganization(): void
    {
        $orgX = $this->orgId($this->workspaceId, 'Org X');
        $orgY = $this->orgId($this->workspaceId, 'Org Y');
        $contactOfX = $this->contactId($this->workspaceId, $orgX, 'Xavier');
        $lead = $this->leadService()->createLead($this->workspaceId, ['name' => 'L', 'organization_id' => $orgY], $this->userId);

        try {
            $this->leadService()->updateLead($this->workspaceId, (string) $lead->id, ['name' => 'L', 'organization_id' => $orgY, 'contact_id' => $contactOfX], $this->userId);
            $this->fail('Expected InvalidRelationshipException');
        } catch (InvalidRelationshipException) {
        }
        $this->assertNull($this->leadService()->getLead($this->workspaceId, (string) $lead->id)?->contactId);
    }

    public function testServiceAcceptsMatchingOrUnassignedContact(): void
    {
        $orgX = $this->orgId($this->workspaceId, 'Org X');
        $orgY = $this->orgId($this->workspaceId, 'Org Y');
        $contactOfX = $this->contactId($this->workspaceId, $orgX, 'Xavier');
        $freeContact = $this->contactId($this->workspaceId, null, 'Free');

        $a = $this->leadService()->createLead($this->workspaceId, ['name' => 'A', 'organization_id' => $orgX, 'contact_id' => $contactOfX], $this->userId);
        $b = $this->leadService()->createLead($this->workspaceId, ['name' => 'B', 'organization_id' => $orgY, 'contact_id' => $freeContact], $this->userId);

        $this->assertSame($contactOfX, $a->contactId);
        $this->assertSame($freeContact, $b->contactId);
        $this->assertSame(2, $this->leadsIn($this->workspaceId));
    }

    // Direct service-layer access to another workspace's lead.

    public function testServiceCannotReadForeignLead(): void
    {
        $foreign = $this->leadService()->createLead($this->workspaceIdB, ['name' => 'Foreign'], $this->userId);

        $this->assertNull($this->leadService()->getLead($this->workspaceId, (string) $foreign->id));
        $this->assertSame([], $this->leadService()->searchLeads($this->workspaceId, 'Foreign'));
    }

    public function testServiceCannotUpdateForeignLead(): void
    {
        $foreign = $this->leadService()->createLead($this->workspaceIdB, ['name' => 'Foreign'], $this->userId);

        try {
            $this->leadService()->updateLead($this->workspaceId, (string) $foreign->id, ['name' => 'Hijacked'], $this->userId);
            $this->fail('Expected DomainException');
        } catch (\DomainException) {
        }
        $this->assertSame('Foreign', $this->leadService()->getLead($this->workspaceIdB, (string) $foreign->id)?->name);
    }

    public function testServiceCannotDeleteForeignLead(): void
    {
        $foreign = $this->leadService()->createLead($this->workspaceIdB, ['name' => 'Foreign'], $this->userId);

        $this->assertFalse($this->leadService()->deleteLead($this->workspaceId, (string) $foreign->id, $this->userId));
        $this->assertSame(1, $this->leadsIn($this->workspaceIdB));
    }

    // Manipulated POST data through the screen.

    public function testPagePostedOwnerAuthorAndWorkspaceAreIgnored(): void
    {
        $notice = $this->page()->handle($this->user(), $this->workspaceId, $this->createForm([
            'name' => 'Posted',
            'owner_id' => $this->outsiderId,
            'created_by' => $this->outsiderId,
            'workspace_id' => $this->workspaceIdB,
        ]));

        $this->assertSame('created', $notice);
        $this->assertSame(0, $this->leadsIn($this->workspaceIdB));
        $leads = $this->leadService()->listLeads($this->workspaceId);
        $this->assertCount(1, $leads);
        $this->assertSame($this->userId, $leads[0]->ownerId);
        $this->assertSame($this->userId, $leads[0]->createdBy);
    }

    public function testPageRejectsContactFromAnotherOrganization(): void
    {
        $orgX = $this->orgId($this->workspaceId, 'Org X');
        $orgY = $this->orgId($this->workspaceId, 'Org Y');
        $contactOfX = $this->contactId($this->workspaceId, $orgX, 'Xavier');

        $notice = $this->page()->handle($this->user(), $this->workspaceId, $this->createForm(['name' => 'X', 'organization_id' => $orgY, 'contact_id' => $contactOfX]));

        $this->assertSame('invalid_relation', $notice);
        $this->assertSame(0, $this->leadsIn($this->workspaceId));
    }

    public function testPageRejectsForeignOrganizationWithOwnContact(): void
    {
        $foreignOrg = $this->orgId($this->workspaceIdB, 'Foreign Org');
        $ownContact = $this->contactId($this->workspaceId, null, 'Own');

        $notice = $this->page()->handle($this->user(), $this->workspaceId, $this->createForm(['name' => 'X', 'organization_id' => $foreignOrg, 'contact_id' => $ownContact]));

        $this->assertSame('invalid_org', $notice);
        $this->assertSame(0, $this->leadsIn($this->workspaceId));
    }

    public function testPageArrayValuesAreDropped(): void
    {
        $notice = $this->page()->handle($this->user(), $this->workspaceId, $this->createForm(['name' => ['Injected'], 'organization_id' => ['x']]));

        $this->assertSame('invalid', $notice);
        $this->assertSame(0, $this->leadsIn($this->workspaceId));
    }

    public function testPageRefusesWorkspaceTheUserIsNotAMemberOf(): void
    {
        try {
            $this->page()->handle($this->user(), $this->workspaceIdB, $this->createForm(['name' => 'X']));
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
        }
        $this->assertSame(0, $this->leadsIn($this->workspaceIdB));
    }

    public function testRenderedNoticeForInvalidRelationIsFixedText(): void
    {
        $html = $this->page()->render($this->user(), $this->workspaceId, ['vendre_notice' => 'invalid_relation']);

        $this->assertStringContainsString('The selected contact does not belong to the selected organization.', $html);
    }
}
