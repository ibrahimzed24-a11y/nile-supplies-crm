<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Domain\Entities\Organization;
use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ContactRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\LeadRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\OrganizationRepository;

/**
 * Phase 4.5, issue A: the repositories enforce workspace scoping, so a direct
 * service or repository call with a foreign or manipulated id cannot read,
 * change, link or delete another workspace's record.
 */
final class WorkspaceScopingTest extends IntegrationTestCase
{
    private function orgInA(string $name = 'Org A'): string
    {
        return (string) $this->orgService()->createOrganization($this->workspaceId, ['name' => $name], $this->userId)->id;
    }

    public function testOwnWorkspaceRecordIsFound(): void
    {
        $id = $this->orgInA();
        $found = (new OrganizationRepository($this->db))->findInWorkspace($this->workspaceId, $id);
        $this->assertNotNull($found);
        $this->assertSame('Org A', $found->name);
        $this->assertNotNull($this->orgService()->getOrganization($this->workspaceId, $id));
    }

    public function testForeignWorkspaceRecordIsNotFound(): void
    {
        $id = $this->orgInA();
        $this->assertNull((new OrganizationRepository($this->db))->findInWorkspace($this->workspaceIdB, $id));
        $this->assertNull($this->orgService()->getOrganization($this->workspaceIdB, $id));
    }

    public function testManipulatedIdsReturnNothing(): void
    {
        $id = $this->orgInA();
        $repo = new OrganizationRepository($this->db);
        $this->assertNull($repo->findInWorkspace($this->workspaceId, $id . "' OR '1'='1"));
        $this->assertNull($repo->findInWorkspace($this->workspaceIdB . "' OR '1'='1", $id));
        $this->assertNull($repo->findInWorkspace('', $id));
        $this->assertNull($repo->findInWorkspace($this->workspaceId, ''));
    }

    public function testUnscopedFindAndDeleteAreRefused(): void
    {
        $id = $this->orgInA();
        $repo = new OrganizationRepository($this->db);
        try {
            $repo->findById($id);
            $this->fail('findById must refuse on a workspace-scoped table');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('unscoped', $e->getMessage());
        }
        $this->expectException(\LogicException::class);
        $repo->delete($id);
    }

    public function testDeleteAgainstForeignRecordIsRefused(): void
    {
        $id = $this->orgInA();
        $repo = new OrganizationRepository($this->db);
        $this->assertFalse($repo->deleteInWorkspace($this->workspaceIdB, $id));
        try {
            $this->assertFalse($this->orgService()->deleteOrganization($this->workspaceIdB, $id, $this->userId));
        } catch (\DomainException $e) {
            $this->addToAssertionCount(1);
        }
        $this->assertNotNull($repo->findInWorkspace($this->workspaceId, $id));
        $this->assertTrue($repo->deleteInWorkspace($this->workspaceId, $id));
        $this->assertNull($repo->findInWorkspace($this->workspaceId, $id));
    }

    public function testUpdateAgainstForeignRecordIsRefused(): void
    {
        $id = $this->orgInA();
        try {
            $this->orgService()->updateOrganization($this->workspaceIdB, $id, ['name' => 'Hacked'], $this->userId);
            $this->fail('service update across workspaces must fail');
        } catch (\DomainException $e) {
            $this->addToAssertionCount(1);
        }

        // Direct repository write: an existing id with a forged workspace.
        $forged = new Organization($id, $this->workspaceIdB, 'Hacked', null, null, null, null, null, null, null, null, null, null, [], $this->userId, null, new \DateTimeImmutable());
        $repo = new OrganizationRepository($this->db);
        try {
            $repo->save($forged);
            $this->fail('repository save across workspaces must fail');
        } catch (CrossWorkspaceAccessException $e) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('Org A', $repo->findInWorkspace($this->workspaceId, $id)->name);
        $this->assertNull($repo->findInWorkspace($this->workspaceIdB, $id));
    }

    public function testDirectLeadServiceCallsAreScoped(): void
    {
        $lead = $this->leadService()->createLead($this->workspaceId, ['name' => 'Lead A', 'qualification_status' => 'new', 'owner_id' => $this->userId], $this->userId);
        $id = (string) $lead->id;
        $this->assertNotNull($this->leadService()->getLead($this->workspaceId, $id));
        $this->assertNull($this->leadService()->getLead($this->workspaceIdB, $id));
        $this->assertFalse($this->leadService()->deleteLead($this->workspaceIdB, $id, $this->userId));
        $this->assertNotNull((new LeadRepository($this->db))->findInWorkspace($this->workspaceId, $id));
    }

    public function testLinkToForeignOrganizationIsRefused(): void
    {
        $orgA = $this->orgInA();
        $this->expectException(CrossWorkspaceAccessException::class);
        $this->leadService()->createLead($this->workspaceIdB, ['name' => 'Lead B', 'qualification_status' => 'new', 'owner_id' => $this->userId, 'organization_id' => $orgA], $this->userId);
    }

    public function testRelationshipLookupsAreScoped(): void
    {
        $orgA = $this->orgInA();
        $this->assertSame([], (new ContactRepository($this->db))->findByOrganization($this->workspaceIdB, $orgA));
        $this->assertSame([], $this->contactService()->findContactsByOrganization($this->workspaceIdB, $orgA));
    }
}
