<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\LeadService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class LeadController extends Controller
{
    public function __construct(
        private LeadService $leadService,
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
        $filters = $status !== '' ? ['qualification_status' => $status] : [];
        $search = $request->query('search', '');

        if ($search !== '') {
            $rows = $this->leadService->searchLeads($ws, $search, $page, $perPage);
        } else {
            $rows = $this->leadService->listLeads($ws, $filters, $page, $perPage);
        }
        $total = $this->leadService->countLeads($ws, $filters);
        $byStatus = $this->leadService->countLeadsByStatus($ws);

        return $this->view('leads/index.php', [
            'page_title' => 'Leads', 'rows' => $rows, 'total' => $total,
            'page' => $page, 'per_page' => $perPage, 'search' => $search,
            'status' => $status, 'by_status' => $byStatus,
        ]);
    }

    public function createForm(Request $request): Response
    {
        $this->requireWorkspace();
        return $this->view('leads/form.php', ['page_title' => 'New Lead', 'mode' => 'create']);
    }

    public function store(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->leadService->createLead($ws, $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/leads', 'Lead created.');
        } catch (\Throwable $e) {
            return $this->view('leads/form.php', [
                'page_title' => 'New Lead', 'mode' => 'create', 'error' => $e->getMessage(), 'data' => $request->all(),
            ]);
        }
    }

    public function show(Request $request, array $params): Response
    {
        $ws = $this->requireWorkspace();
        $lead = $this->leadService->getLead($ws, $params['id']);
        if ($lead === null) {
            return $this->redirect('/leads', 'Lead not found.');
        }
        return $this->view('leads/show.php', ['page_title' => 'Lead', 'lead' => $lead]);
    }

    public function editForm(Request $request, array $params): Response
    {
        $ws = $this->requireWorkspace();
        $lead = $this->leadService->getLead($ws, $params['id']);
        if ($lead === null) {
            return $this->redirect('/leads', 'Lead not found.');
        }
        return $this->view('leads/form.php', ['page_title' => 'Edit Lead', 'mode' => 'edit', 'lead' => $lead]);
    }

    public function update(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->leadService->updateLead($ws, $params['id'], $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/leads/' . $params['id'], 'Lead updated.');
        } catch (\Throwable $e) {
            return $this->view('leads/form.php', [
                'page_title' => 'Edit Lead', 'mode' => 'edit', 'lead' => $this->leadService->getLead($ws, $params['id']),
                'error' => $e->getMessage(), 'data' => $request->all(),
            ]);
        }
    }

    public function delete(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->leadService->deleteLead($ws, $params['id'], $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/leads', 'Lead deleted.');
        } catch (\Throwable $e) {
            return $this->redirect('/leads/' . $params['id'], $e->getMessage());
        }
    }

    public function convert(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $result = $this->leadService->convertToDeal($ws, $params['id'], $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/deals/' . $result['deal']->id, 'Lead converted to deal.');
        } catch (\Throwable $e) {
            return $this->redirect('/leads/' . $params['id'], $e->getMessage());
        }
    }
}
