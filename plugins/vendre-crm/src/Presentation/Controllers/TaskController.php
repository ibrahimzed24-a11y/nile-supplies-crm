<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\TaskService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class TaskController extends Controller
{
    public function __construct(
        private TaskService $taskService,
        AuthService $auth,
        Csrf $csrf,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function index(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $filter = $request->query('filter', 'all'); // all, today, overdue, upcoming, completed
        $rows = match ($filter) {
            'today' => $this->taskService->findDueToday($ws),
            'overdue' => $this->taskService->findOverdue($ws),
            'completed' => $this->taskService->findCompleted($ws),
            default => $this->taskService->listTasks($ws, [], 1, 100),
        };

        return $this->view('tasks/index.php', [
            'page_title' => 'Tasks', 'rows' => $rows, 'filter' => $filter,
        ]);
    }

    public function store(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->taskService->createTask($ws, $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/tasks', 'Task created.');
        } catch (\Throwable $e) {
            return $this->redirect('/tasks', $e->getMessage());
        }
    }

    public function update(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->taskService->updateTask($ws, $params['id'], $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/tasks', 'Task updated.');
        } catch (\Throwable $e) {
            return $this->redirect('/tasks', $e->getMessage());
        }
    }

    public function delete(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        $this->taskService->deleteTask($ws, $params['id'], $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
        return $this->redirect('/tasks', 'Task deleted.');
    }
}
