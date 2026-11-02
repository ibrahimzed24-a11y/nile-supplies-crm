<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\DealService;
use Vendre\Crm\Application\Services\PipelineStageService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class PipelineController extends Controller
{
    public function __construct(
        private DealService $dealService,
        private PipelineStageService $stageService,
        AuthService $auth,
        Csrf $csrf,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function stages(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $stages = $this->stageService->listStages($ws);
        return $this->view('pipeline/stages.php', ['page_title' => 'Pipeline Stages', 'stages' => $stages]);
    }

    public function storeStage(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->stageService->createStage($ws, $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/pipeline/stages', 'Stage created.');
        } catch (\Throwable $e) {
            $stages = $this->stageService->listStages($ws);
            return $this->view('pipeline/stages.php', [
                'page_title' => 'Pipeline Stages', 'stages' => $stages, 'error' => $e->getMessage(), 'data' => $request->all(),
            ]);
        }
    }

    public function updateStage(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->stageService->updateStage($ws, $params['id'], $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/pipeline/stages', 'Stage updated.');
        } catch (\Throwable $e) {
            return $this->redirect('/pipeline/stages', $e->getMessage());
        }
    }

    public function deleteStage(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->stageService->deleteStage($ws, $params['id'], $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/pipeline/stages', 'Stage deleted.');
        } catch (\Throwable $e) {
            return $this->redirect('/pipeline/stages', $e->getMessage());
        }
    }

    public function kanban(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $stages = $this->stageService->listStages($ws);
        $columns = [];
        foreach ($stages as $stage) {
            $columns[$stage->id] = [
                'stage' => $stage,
                'deals' => $this->dealService->findDealsByStage($ws, $stage->id ?? '', 1, 100),
            ];
        }
        return $this->view('pipeline/kanban.php', ['page_title' => 'Pipeline Kanban', 'columns' => $columns, 'stages' => $stages]);
    }

    public function seed(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        $existing = $this->stageService->listStages($ws);
        if ($existing !== []) {
            return $this->redirect('/pipeline/stages', 'Pipeline stages already exist.');
        }
        $this->stageService->seedDefaultStages($ws, $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
        return $this->redirect('/pipeline/kanban', 'Default pipeline stages created.');
    }
}
