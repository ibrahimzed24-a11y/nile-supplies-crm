<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\ActivityService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class ActivityController extends Controller
{
    public function __construct(
        private ActivityService $activityService,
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
        $type = $request->query('type', '');
        $filters = $type !== '' ? ['activity_type' => $type] : [];
        $rows = $this->activityService->listActivities($ws, $filters, $page, $perPage);
        $total = $this->activityService->countActivities($ws, $filters);

        return $this->view('activities/index.php', [
            'page_title' => 'Activities', 'rows' => $rows, 'total' => $total,
            'page' => $page, 'per_page' => $perPage, 'type' => $type,
        ]);
    }

    public function store(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->activityService->createActivity($ws, $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect($this->input($request, 'redirect', '/activities'), 'Activity logged.');
        } catch (\Throwable $e) {
            return $this->redirect('/activities', $e->getMessage());
        }
    }

    public function delete(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        $this->activityService->deleteActivity($ws, $params['id'], $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
        return $this->redirect('/activities', 'Activity deleted.');
    }
}
