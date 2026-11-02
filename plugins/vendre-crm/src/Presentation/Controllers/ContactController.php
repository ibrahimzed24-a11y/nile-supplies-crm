<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\ContactService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class ContactController extends Controller
{
    public function __construct(
        private ContactService $contactService,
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
        $search = $request->query('search', '');
        $orgFilter = $request->query('organization', '');
        $filters = $orgFilter !== '' ? ['organization_id' => $orgFilter] : [];

        if ($search !== '') {
            $rows = $this->contactService->searchContacts($ws, $search, $page, $perPage);
        } else {
            $rows = $this->contactService->listContacts($ws, $filters, $page, $perPage);
        }
        $total = $this->contactService->countContacts($ws, $filters);

        return $this->view('contacts/index.php', [
            'page_title' => 'Contacts', 'rows' => $rows, 'total' => $total,
            'page' => $page, 'per_page' => $perPage, 'search' => $search, 'organization' => $orgFilter,
        ]);
    }

    public function createForm(Request $request): Response
    {
        $this->requireWorkspace();
        $orgId = $request->query('organization', '');
        return $this->view('contacts/form.php', ['page_title' => 'New Contact', 'mode' => 'create', 'organization' => $orgId]);
    }

    public function store(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->contactService->createContact($ws, $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/contacts', 'Contact created.');
        } catch (\Throwable $e) {
            return $this->view('contacts/form.php', [
                'page_title' => 'New Contact', 'mode' => 'create', 'error' => $e->getMessage(), 'data' => $request->all(),
            ]);
        }
    }

    public function show(Request $request, array $params): Response
    {
        $ws = $this->requireWorkspace();
        $c = $this->contactService->getContact($ws, $params['id']);
        if ($c === null) {
            return $this->redirect('/contacts', 'Contact not found.');
        }
        $related = $this->contactService->findContactsByOrganization($ws, $c->organizationId ?? '');
        return $this->view('contacts/show.php', ['page_title' => 'Contact', 'contact' => $c, 'related' => $related]);
    }

    public function editForm(Request $request, array $params): Response
    {
        $ws = $this->requireWorkspace();
        $c = $this->contactService->getContact($ws, $params['id']);
        if ($c === null) {
            return $this->redirect('/contacts', 'Contact not found.');
        }
        return $this->view('contacts/form.php', ['page_title' => 'Edit Contact', 'mode' => 'edit', 'contact' => $c]);
    }

    public function update(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->contactService->updateContact($ws, $params['id'], $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/contacts/' . $params['id'], 'Contact updated.');
        } catch (\Throwable $e) {
            return $this->view('contacts/form.php', [
                'page_title' => 'Edit Contact', 'mode' => 'edit', 'contact' => $this->contactService->getContact($ws, $params['id']),
                'error' => $e->getMessage(), 'data' => $request->all(),
            ]);
        }
    }

    public function delete(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        $this->contactService->deleteContact($ws, $params['id'], $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
        return $this->redirect('/contacts', 'Contact deleted.');
    }
}
