<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Domain\RepositoryInterfaces\ActivityRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DealRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\LeadRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\OrganizationRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\TaskRepositoryInterface;

/**
 * Dashboard metrics. Every calculation is scoped to a single workspace.
 *
 * @return array<string, mixed>
 */
class DashboardService
{
    public function __construct(
        private OrganizationRepositoryInterface $orgRepo,
        private LeadRepositoryInterface $leadRepo,
        private DealRepositoryInterface $dealRepo,
        private TaskRepositoryInterface $taskRepo,
        private ActivityRepositoryInterface $activityRepo,
    ) {}

    public function metrics(string $workspaceId): array
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');

        $totalLeads = $this->leadRepo->countByWorkspace($workspaceId);
        $leadsByStatus = $this->leadRepo->countByWorkspace($workspaceId, []); // all
        // per-status counts
        $statuses = ['new', 'researching', 'contacted', 'qualified', 'unqualified', 'converted'];
        $leadCounts = [];
        foreach ($statuses as $s) {
            $leadCounts[$s] = $this->leadRepo->countByWorkspace($workspaceId, ['qualification_status' => $s]);
        }

        $totalDeals = $this->dealRepo->countByWorkspace($workspaceId);
        $wonDeals = $this->dealRepo->countWonDeals($workspaceId);
        $lostDeals = $this->dealRepo->countLostDeals($workspaceId);
        $openDeals = $totalDeals - $wonDeals - $lostDeals;

        $pipelineValue = $this->dealRepo->pipelineValue($workspaceId);

        $tasksDueToday = count($this->taskRepo->findDueToday($workspaceId));
        $overdueTasks = count($this->taskRepo->findOverdue($workspaceId));

        $totalOrganizations = $this->orgRepo->countByWorkspace($workspaceId);

        $convertedLeads = $leadCounts['converted'] ?? 0;
        $qualifiedLeads = $leadCounts['qualified'] ?? 0;
        $conversionRate = $totalLeads > 0 ? round(($convertedLeads / $totalLeads) * 100, 2) : 0;
        $qualificationRate = $totalLeads > 0 ? round(($qualifiedLeads / $totalLeads) * 100, 2) : 0;

        $wonRate = $totalDeals > 0 ? round(($wonDeals / $totalDeals) * 100, 2) : 0;

        return [
            'workspace_id' => $workspaceId,
            'total_leads' => $totalLeads,
            'leads_by_status' => $leadCounts,
            'new_leads' => $leadCounts['new'] ?? 0,
            'qualified_leads' => $qualifiedLeads,
            'converted_leads' => $convertedLeads,
            'contacted_leads' => $leadCounts['contacted'] ?? 0,
            'total_deals' => $totalDeals,
            'open_deals' => $openDeals,
            'won_deals' => $wonDeals,
            'lost_deals' => $lostDeals,
            'total_pipeline_value' => $pipelineValue,
            'total_organizations' => $totalOrganizations,
            'tasks_due_today' => $tasksDueToday,
            'overdue_tasks' => $overdueTasks,
            'conversion_rate' => $conversionRate,
            'qualification_rate' => $qualificationRate,
            'won_rate' => $wonRate,
            'generated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];
    }

    public function recentActivities(string $workspaceId, int $limit = 10): array
    {
        return $this->activityRepo->findByWorkspace($workspaceId, [], 1, $limit);
    }
}
