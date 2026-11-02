<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\ReportingService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class ReportController extends Controller
{
    public function __construct(
        private ReportingService $reportService,
        AuthService $auth,
        Csrf $csrf,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function index(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $report = $request->query('report', 'leads');

        $data = match ($report) {
            'leads' => $this->reportService->leadGeneration($ws),
            'qualification' => $this->reportService->leadQualification($ws),
            'deals' => $this->reportService->dealReport($ws),
            'conversion' => $this->reportService->conversionRates($ws),
            'followup' => $this->reportService->followupCompletion($ws),
            'performance' => $this->reportService->salesPerformance($ws),
            default => $this->reportService->leadGeneration($ws),
        };

        return $this->view('reports/index.php', [
            'page_title' => 'Reports', 'report' => $report, 'data' => $data,
        ]);
    }
}
