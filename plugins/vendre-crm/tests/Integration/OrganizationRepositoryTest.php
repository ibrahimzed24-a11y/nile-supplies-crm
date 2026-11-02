<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Infrastructure\Persistence\Repositories\OrganizationRepository;

class OrganizationRepositoryTest extends IntegrationTestCase
{
    public function testCreateAndFindOrganizationWithinWorkspace(): void
    {
        $repo = new OrganizationRepository($this->db);
        $id = $repo->save(new \Vendre\Crm\Domain\Entities\Organization(
            null, $this->workspaceId, 'Acme Corp', 'https://acme.test', 'Tech', 'US', 'NYC',
            '123 Main St', 'hello@acme.test', '+1234567890', '11-50', 'website', 'notes',
            ['tag1'], $this->userId, $this->userId, new \DateTimeImmutable()
        ));

        $found = $repo->findInWorkspace($this->workspaceId, $id);
        $this->assertNotNull($found);
        $this->assertSame('Acme Corp', $found->name);
        $this->assertSame($this->workspaceId, $found->workspaceId);
    }

    public function testFindByWorkspaceReturnsOnlyThatWorkspace(): void
    {
        $repo = new OrganizationRepository($this->db);
        $repo->save(new \Vendre\Crm\Domain\Entities\Organization(
            null, $this->workspaceId, 'Acme Corp', null, null, null, null, null, null, null, null, null, null,
            [], $this->userId, null, new \DateTimeImmutable()
        ));
        $repo->save(new \Vendre\Crm\Domain\Entities\Organization(
            null, $this->workspaceIdB, 'Agency Corp', null, null, null, null, null, null, null, null, null, null,
            [], $this->userId, null, new \DateTimeImmutable()
        ));

        $vs = $repo->findByWorkspace($this->workspaceId);
        $as = $repo->findByWorkspace($this->workspaceIdB);

        $this->assertCount(1, $vs);
        $this->assertCount(1, $as);
        $this->assertSame('Acme Corp', $vs[0]->name);
        $this->assertSame('Agency Corp', $as[0]->name);
    }

    public function testCountAndSearch(): void
    {
        $repo = new OrganizationRepository($this->db);
        $repo->save(new \Vendre\Crm\Domain\Entities\Organization(
            null, $this->workspaceId, 'Globex Corporation', null, 'Tech', null, null, null, null, null, null, null, null,
            [], $this->userId, null, new \DateTimeImmutable()
        ));
        $repo->save(new \Vendre\Crm\Domain\Entities\Organization(
            null, $this->workspaceId, 'Stark Industries', null, 'Tech', null, null, null, null, null, null, null, null,
            [], $this->userId, null, new \DateTimeImmutable()
        ));

        $this->assertSame(2, $repo->countByWorkspace($this->workspaceId));
        $this->assertSame(0, $repo->countByWorkspace($this->workspaceIdB));

        $results = $repo->search($this->workspaceId, 'Globex');
        $this->assertCount(1, $results);
        $this->assertSame('Globex Corporation', $results[0]->name);
    }

    public function testUpdateAndDelete(): void
    {
        $repo = new OrganizationRepository($this->db);
        $id = $repo->save(new \Vendre\Crm\Domain\Entities\Organization(
            null, $this->workspaceId, 'Old Name', null, null, null, null, null, null, null, null, null, null,
            [], $this->userId, null, new \DateTimeImmutable()
        ));

        $updated = new \Vendre\Crm\Domain\Entities\Organization(
            $id, $this->workspaceId, 'New Name', null, null, null, null, null, null, null, null, null, null,
            [], $this->userId, null, new \DateTimeImmutable()
        );
        $repo->save($updated);
        $this->assertSame('New Name', $repo->findInWorkspace($this->workspaceId, $id)->name);

        $this->assertTrue($repo->deleteInWorkspace($this->workspaceId, $id));
        $this->assertNull($repo->findInWorkspace($this->workspaceId, $id));
    }

    public function testMissingWorkspaceContextIsolated(): void
    {
        // A repository scoped to workspace B must not see workspace A records.
        $repo = new OrganizationRepository($this->db);
        $repo->save(new \Vendre\Crm\Domain\Entities\Organization(
            null, $this->workspaceId, 'Secret Corp', null, null, null, null, null, null, null, null, null, null,
            [], $this->userId, null, new \DateTimeImmutable()
        ));

        $this->assertSame(0, count($repo->findByWorkspace($this->workspaceIdB)));
    }
}
