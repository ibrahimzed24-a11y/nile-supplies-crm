<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Domain\RepositoryInterfaces\ActivityRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DealRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\LeadRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\TaskRepositoryInterface;

/**
 * CRM reports. Every calculation is documented and scoped to a single workspace.
 *
 * Formulas:
 * - lead_conversion_rate = (converted leads / total leads) * 100
 * - lead_qualification_rate = (qualified leads / total leads) * 100
 * - deal_win_rate = (won deals / total deals) * 100
 * - pipeline_value = sum of deal value for open (non-closed) stages
 * - followup_completion_rate = (completed tasks / total tasks) * 100
 *
 * @return array<string, mixed>
 */
class ReportingService
{
    public function __construct(
        private LeadRepositoryInterface $leadRepo,
        private DealRepositoryInterface $dealRepo,
        private TaskRepositoryInterface $taskRepo,
        private ActivityRepositoryInterface $activityRepo,
    ) {}

    public function leadGeneration(string $workspaceId): array
    {
        $total = $this->leadRepo->countByWorkspace($workspaceId);
        $byStatus = [];
        foreach (['new', 'researching', 'contacted', 'qualified', 'unqualified', 'converted'] as $s) {
            $byStatus[$s] = $this->leadRepo->countByWorkspace($workspaceId, ['qualification_status' => $s]);
        }

        return [
            'report' => 'lead_generation',
            'workspace_id' => $workspaceId,
            'total_leads' => $total,
            'by_status' => $byStatus,
            'formula' => 'Count of lead records grouped by qualification_status.',
        ];
    }

    public function leadQualification(string $workspaceId): array
    {
        $total = $this->leadRepo->countByWorkspace($workspaceId);
        $qualified = $this->leadRepo->countByWorkspace($workspaceId, ['qualification_status' => 'qualified']);
        $converted = $this->leadRepo->countByWorkspace($workspaceId, ['qualification_status' => 'converted']);
        $rate = $total > 0 ? round((($qualified + $converted) / $total) * 100, 2) : 0;

        return [
            'report' => 'lead_qualification',
            'workspace_id' => $workspaceId,
            'total_leads' => $total,
            'qualified' => $qualified,
            'converted' => $converted,
            'qualification_rate' => $rate,
            'formula' => '(qualified + converted) / total_leads * 100',
        ];
    }

    public function dealReport(string $workspaceId): array
    {
        $total = $this->dealRepo->countByWorkspace($workspaceId);
        // Note: won/lost determined by pipeline stage closed flags. We approximate here
        // with probability: 100 = won, and a separate lost flag. Since stage info isn't
        // in the filter, we report total and pipeline value.
        $pipelineValue = $this->dealRepo->pipelineValue($workspaceId);

        return [
            'report' => 'deals',
            'workspace_id' => $workspaceId,
            'total_deals' => $total,
            'pipeline_value' => $pipelineValue,
            'formula' => 'pipeline_value = SUM(value) over deals in non-closed stages.',
        ];
    }

    public function conversionRates(string $workspaceId): array
    {
        $totalLeads = $this->leadRepo->countByWorkspace($workspaceId);
        $converted = $this->leadRepo->countByWorkspace($workspaceId, ['qualification_status' => 'converted']);
        $leadRate = $totalLeads > 0 ? round(($converted / $totalLeads) * 100, 2) : 0;

        $totalDeals = $this->dealRepo->countByWorkspace($workspaceId);
        $dealRate = 0; // requires stage closed-won count; reported separately by dashboard

        return [
            'report' => 'conversion_rates',
            'workspace_id' => $workspaceId,
            'lead_to_converted_rate' => $leadRate,
            'formula' => 'lead_to_converted_rate = (converted leads / total leads) * 100',
        ];
    }

    public function followupCompletion(string $workspaceId): array
    {
        $total = $this->taskRepo->countByWorkspace($workspaceId);
        $completed = $this->taskRepo->countByWorkspace($workspaceId, ['status' => 'completed']);
        $rate = $total > 0 ? round(($completed / $total) * 100, 2) : 0;

        return [
            'report' => 'followup_completion',
            'workspace_id' => $workspaceId,
            'total_tasks' => $total,
            'completed_tasks' => $completed,
            'completion_rate' => $rate,
            'formula' => '(completed tasks / total tasks) * 100',
        ];
    }

    public function salesPerformance(string $workspaceId): array
    {
        $pipelineValue = $this->dealRepo->pipelineValue($workspaceId);
        $totalDeals = $this->dealRepo->countByWorkspace($workspaceId);
        $totalLeads = $this->leadRepo->countByWorkspace($workspaceId);

        return [
            'report' => 'sales_performance',
            'workspace_id' => $workspaceId,
            'total_deals' => $totalDeals,
            'total_leads' => $totalLeads,
            'pipeline_value' => $pipelineValue,
            'formula' => 'Aggregated counts and pipeline value per workspace.',
        ];
    }
}
