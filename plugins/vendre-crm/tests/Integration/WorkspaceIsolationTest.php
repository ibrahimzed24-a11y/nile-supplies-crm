<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

class WorkspaceIsolationTest extends IntegrationTestCase
{
    public function testOrganizationCannotCrossWorkspaceById(): void
    {
        $svc = $this->orgService();
        $orgA = $svc->createOrganization($this->workspaceId, ['name' => 'Workspace A Org'], $this->userId);

        // Attempt to read org A using workspace B context -> must fail.
        $got = $svc->getOrganization($this->workspaceIdB, $orgA->id ?? '');
        $this->assertNull($got);

        // Attempt to update org A using workspace B context -> must throw.
        $this->expectException(\DomainException::class);
        $svc->updateOrganization($this->workspaceIdB, $orgA->id ?? '', ['name' => 'Hacked'], $this->userId);
    }

    public function testDashboardMetricsAreWorkspaceScoped(): void
    {
        $svc = $this->dashboardService();
        $this->leadService()->createLead($this->workspaceId, ['name' => 'Lead A', 'qualification_status' => 'new', 'owner_id' => $this->userId], $this->userId);
        $this->leadService()->createLead($this->workspaceIdB, ['name' => 'Lead B', 'qualification_status' => 'new', 'owner_id' => $this->userId], $this->userId);

        $mA = $svc->metrics($this->workspaceId);
        $mB = $svc->metrics($this->workspaceIdB);
        $this->assertSame(1, $mA['total_leads']);
        $this->assertSame(1, $mB['total_leads']);
    }

    public function testTaskQueriesAreWorkspaceScoped(): void
    {
        $svc = $this->taskService();
        $svc->createTask($this->workspaceId, ['title' => 'Task A', 'due_date' => date('Y-m-d'), 'owner_id' => $this->userId], $this->userId);
        $svc->createTask($this->workspaceIdB, ['title' => 'Task B', 'due_date' => date('Y-m-d'), 'owner_id' => $this->userId], $this->userId);

        $this->assertSame(1, count($svc->findDueToday($this->workspaceId)));
        $this->assertSame(1, count($svc->findDueToday($this->workspaceIdB)));
    }
}
