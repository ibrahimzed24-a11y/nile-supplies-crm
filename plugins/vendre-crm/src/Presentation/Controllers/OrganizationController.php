<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\OrganizationService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class OrganizationController extends Controller
{
    public function __construct(
        private OrganizationService $orgService,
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
        $filters = [];
        $search = $request->query('search', '');
        if ($search !== '') {
            $rows = $this->orgService->searchOrganizations($ws, $search, $page, $perPage);
        } else {
            $rows = $this->orgService->listOrganizations($ws, $filters, $page, $perPage);
        }
        $total = $this->orgService->countOrganizations($ws, $filters);

        return $this->view('organizations/index.php', [
            'page_title' => 'Organizations',
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'search' => $search,
        ]);
    }

    public function createForm(Request $request): Response
    {
        $this->requireWorkspace();
        return $this->view('organizations/form.php', ['page_title' => 'New Organization', 'mode' => 'create']);
    }

    public function store(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->orgService->createOrganization($ws, $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/organizations', 'Organization created.');
        } catch (\Throwable $e) {
            return $this->view('organizations/form.php', [
                'page_title' => 'New Organization', 'mode' => 'create', 'error' => $e->getMessage(), 'data' => $request->all(),
            ]);
        }
    }

    public function show(Request $request, array $params): Response
    {
        $ws = $this->requireWorkspace();
        $org = $this->orgService->getOrganization($ws, $params['id']);
        if ($org === null) {
            return $this->redirect('/organizations', 'Organization not found.');
        }
        return $this->view('organizations/show.php', ['page_title' => 'Organization', 'org' => $org]);
    }

    public function editForm(Request $request, array $params): Response
    {
        $ws = $this->requireWorkspace();
        $org = $this->orgService->getOrganization($ws, $params['id']);
        if ($org === null) {
            return $this->redirect('/organizations', 'Organization not found.');
        }
        return $this->view('organizations/form.php', [
            'page_title' => 'Edit Organization', 'mode' => 'edit', 'org' => $org,
        ]);
    }

    public function update(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->orgService->updateOrganization($ws, $params['id'], $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/organizations/' . $params['id'], 'Organization updated.');
        } catch (\Throwable $e) {
            return $this->view('organizations/form.php', [
                'page_title' => 'Edit Organization', 'mode' => 'edit', 'org' => $this->orgService->getOrganization($ws, $params['id']),
                'error' => $e->getMessage(), 'data' => $request->all(),
            ]);
        }
    }

    public function delete(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        $this->orgService->deleteOrganization($ws, $params['id'], $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
        return $this->redirect('/organizations', 'Organization deleted.');
    }
}
