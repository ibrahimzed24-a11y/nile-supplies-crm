<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;

final class OrganizationDeletionGuardTest extends IntegrationTestCase
{
    public function testOrganizationWithContactCannotBeDeleted(): void
    {
        $org = $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Has Contacts'], $this->userId);
        $contact = $this->contactService()->createContact($this->workspaceId, ['first_name' => 'Dep', 'last_name' => 'Endent', 'organization_id' => (string) $org->id], $this->userId);

        try {
            $this->orgService()->deleteOrganization($this->workspaceId, (string) $org->id, $this->userId);
            $this->fail('Expected DeletionBlockedException');
        } catch (DeletionBlockedException $e) {
            $this->assertSame(1, $e->counts['contacts'] ?? 0);
            $this->assertSame('This organization still has linked records.', $e->getMessage());
        }

        $this->assertNotNull($this->orgService()->getOrganization($this->workspaceId, (string) $org->id));
        $kept = $this->contactService()->getContact($this->workspaceId, (string) $contact->id);
        $this->assertNotNull($kept);
        $this->assertSame((string) $org->id, $kept->organizationId);
    }

    public function testOrganizationWithoutDependentsCanBeDeleted(): void
    {
        $org = $this->orgService()->createOrganization($this->workspaceId, ['name' => 'Alone'], $this->userId);

        $this->assertTrue($this->orgService()->deleteOrganization($this->workspaceId, (string) $org->id, $this->userId));
        $this->assertNull($this->orgService()->getOrganization($this->workspaceId, (string) $org->id));
    }

    public function testForeignWorkspaceDeleteIsNotFoundEvenWithDependents(): void
    {
        $org = $this->orgService()->createOrganization($this->workspaceIdB, ['name' => 'Foreign'], $this->userId);
        $this->contactService()->createContact($this->workspaceIdB, ['first_name' => 'B', 'last_name' => 'Side', 'organization_id' => (string) $org->id], $this->userId);

        $this->assertFalse($this->orgService()->deleteOrganization($this->workspaceId, (string) $org->id, $this->userId));
        $this->assertNotNull($this->orgService()->getOrganization($this->workspaceIdB, (string) $org->id));
    }
}
