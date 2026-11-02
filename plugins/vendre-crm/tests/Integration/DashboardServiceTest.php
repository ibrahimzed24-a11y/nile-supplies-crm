<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

class DashboardServiceTest extends IntegrationTestCase
{
    public function testMetricsCalculateFromDatabase(): void
    {
        $leadSvc = $this->leadService();
        $dealSvc = $this->dealService();
        $taskSvc = $this->taskService();

        $leadSvc->createLead($this->workspaceId, ['name' => 'L1', 'qualification_status' => 'converted', 'owner_id' => $this->userId], $this->userId);
        $leadSvc->createLead($this->workspaceId, ['name' => 'L2', 'qualification_status' => 'new', 'owner_id' => $this->userId], $this->userId);

        $this->db->execute(
            'INSERT INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`, `sort_order`, `is_default`, `is_closed_won`, `is_closed_lost`) VALUES (?, ?, ?, ?, 1, 1, 0, 0)',
            ['stage-open', $this->workspaceId, 'Open', 'open']
        );
        $this->db->execute(
            'INSERT INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`, `sort_order`, `is_default`, `is_closed_won`, `is_closed_lost`) VALUES (?, ?, ?, ?, 2, 0, 1, 0)',
            ['stage-won', $this->workspaceId, 'Won', 'won']
        );
        $this->db->execute(
            'INSERT INTO `pipeline_stages` (`id`, `workspace_id`, `name`, `slug`, `sort_order`, `is_default`, `is_closed_won`, `is_closed_lost`) VALUES (?, ?, ?, ?, 3, 0, 0, 1)',
            ['stage-lost', $this->workspaceId, 'Lost', 'lost']
        );
        $dealSvc->createDeal($this->workspaceId, [
            'pipeline_stage_id' => 'stage-open', 'name' => 'D1', 'value' => 1000.00, 'currency' => 'USD',
            'probability' => 50, 'owner_id' => $this->userId,
        ], $this->userId);
        $dealSvc->createDeal($this->workspaceId, [
            'pipeline_stage_id' => 'stage-won', 'name' => 'D2', 'value' => 2000.00, 'currency' => 'USD',
            'probability' => 100, 'owner_id' => $this->userId,
        ], $this->userId);
        $dealSvc->createDeal($this->workspaceId, [
            'pipeline_stage_id' => 'stage-lost', 'name' => 'D3', 'value' => 500.00, 'currency' => 'USD',
            'probability' => 0, 'owner_id' => $this->userId,
        ], $this->userId);

        $taskSvc->createTask($this->workspaceId, ['title' => 'T1', 'due_date' => date('Y-m-d'), 'owner_id' => $this->userId], $this->userId);

        $metrics = $this->dashboardService()->metrics($this->workspaceId);

        $this->assertSame(2, $metrics['total_leads']);
        $this->assertSame(1, $metrics['converted_leads']);
        $this->assertSame(50.0, $metrics['conversion_rate']);
        $this->assertSame(1000.00, $metrics['total_pipeline_value']);
        $this->assertSame(3, $metrics['total_deals']);
        $this->assertSame(1, $metrics['won_deals']);
        $this->assertSame(1, $metrics['lost_deals']);
        $this->assertSame(1, $metrics['open_deals']);
        $this->assertSame(1, $metrics['tasks_due_today']);
        $this->assertArrayHasKey('generated_at', $metrics);
    }
}
