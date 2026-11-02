<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\ResearchService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class ResearchController extends Controller
{
    public function __construct(
        private ResearchService $researchService,
        AuthService $auth,
        Csrf $csrf,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function index(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $page = (int) ($request->query('page', 1));
        $perPage = (int) ($request->query('per_page', 25));
        $status = $request->query('status', '');
        $filters = $status !== '' ? ['verification_status' => $status] : [];
        $rows = $this->researchService->listResearch($ws, $filters, $page, $perPage);
        $total = $this->researchService->countResearch($ws, $filters);
        $due = $this->researchService->findDueForVerification($ws);

        return $this->view('research/index.php', [
            'page_title' => 'Research', 'rows' => $rows, 'total' => $total,
            'page' => $page, 'per_page' => $perPage, 'status' => $status, 'due' => $due,
        ]);
    }

    public function store(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->researchService->createResearch($ws, $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/research', 'Research record created.');
        } catch (\Throwable $e) {
            return $this->redirect('/research', $e->getMessage());
        }
    }

    public function delete(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        $this->researchService->deleteResearch($ws, $params['id'], $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
        return $this->redirect('/research', 'Research record deleted.');
    }
}
