<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\DashboardService;
use Vendre\Crm\Application\Services\TaskService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class HomeController extends Controller
{
    public function __construct(
        private DashboardService $dashboard,
        private TaskService $tasks,
        AuthService $auth,
        Csrf $csrf,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function index(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $metrics = $this->dashboard->metrics($ws);
        $recent = $this->dashboard->recentActivities($ws, 10);
        $todayTasks = $this->tasks->findDueToday($ws);
        $overdue = $this->tasks->findOverdue($ws);

        return $this->view('dashboard.php', [
            'page_title' => 'Dashboard',
            'metrics' => $metrics,
            'recent' => $recent,
            'today_tasks' => $todayTasks,
            'overdue_tasks' => $overdue,
        ]);
    }

    public function asset(Request $request, array $params): Response
    {
        $file = $params['file'] ?? '';
        if ($file === '' || str_contains($file, '..')) {
            return new Response('Not Found', 404);
        }
        $path = __DIR__ . '/../../../public/assets/' . $file;
        if (!file_exists($path) || !is_file($path)) {
            return new Response('Not Found', 404);
        }
        $mime = mime_content_type($path) ?? 'application/octet-stream';
        return new Response(file_get_contents($path), 200, $mime);
    }
}
