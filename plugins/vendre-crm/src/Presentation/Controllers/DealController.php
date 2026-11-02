<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\DealService;
use Vendre\Crm\Application\Services\PipelineStageService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class DealController extends Controller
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

    public function index(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $page = (int) ($request->query('page', 1));
        $perPage = (int) ($request->query('per_page', 25));
        $stage = $request->query('stage', '');
        $filters = $stage !== '' ? ['pipeline_stage_id' => $stage] : [];

        $rows = $this->dealService->listDeals($ws, $filters, $page, $perPage);
        $total = $this->dealService->countDeals($ws, $filters);
        $pipelineValue = $this->dealService->pipelineValue($ws);

        return $this->view('deals/index.php', [
            'page_title' => 'Deals', 'rows' => $rows, 'total' => $total,
            'page' => $page, 'per_page' => $perPage, 'stage' => $stage,
            'pipeline_value' => $pipelineValue,
        ]);
    }

    public function createForm(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $stages = $this->stageService->listStages($ws);
        return $this->view('deals/form.php', ['page_title' => 'New Deal', 'mode' => 'create', 'stages' => $stages]);
    }

    public function store(Request $request): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->dealService->createDeal($ws, $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/deals', 'Deal created.');
        } catch (\Throwable $e) {
            $stages = $this->stageService->listStages($ws);
            return $this->view('deals/form.php', [
                'page_title' => 'New Deal', 'mode' => 'create', 'stages' => $stages,
                'error' => $e->getMessage(), 'data' => $request->all(),
            ]);
        }
    }

    public function show(Request $request, array $params): Response
    {
        $ws = $this->requireWorkspace();
        $deal = $this->dealService->getDeal($ws, $params['id']);
        if ($deal === null) {
            return $this->redirect('/deals', 'Deal not found.');
        }
        return $this->view('deals/show.php', ['page_title' => 'Deal', 'deal' => $deal]);
    }

    public function editForm(Request $request, array $params): Response
    {
        $ws = $this->requireWorkspace();
        $deal = $this->dealService->getDeal($ws, $params['id']);
        if ($deal === null) {
            return $this->redirect('/deals', 'Deal not found.');
        }
        $stages = $this->stageService->listStages($ws);
        return $this->view('deals/form.php', [
            'page_title' => 'Edit Deal', 'mode' => 'edit', 'deal' => $deal, 'stages' => $stages,
        ]);
    }

    public function update(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        try {
            $this->dealService->updateDeal($ws, $params['id'], $request->all(), $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->redirect('/deals/' . $params['id'], 'Deal updated.');
        } catch (\Throwable $e) {
            $ws = $this->requireWorkspace();
            $stages = $this->stageService->listStages($ws);
            return $this->view('deals/form.php', [
                'page_title' => 'Edit Deal', 'mode' => 'edit', 'deal' => $this->dealService->getDeal($ws, $params['id']),
                'stages' => $stages, 'error' => $e->getMessage(), 'data' => $request->all(),
            ]);
        }
    }

    public function delete(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        $this->dealService->deleteDeal($ws, $params['id'], $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
        return $this->redirect('/deals', 'Deal deleted.');
    }

    public function moveStage(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        $stageId = $this->input($request, 'stage_id', '');
        if ($stageId === '') {
            return $this->json(['error' => 'Stage required.'], 400);
        }
        try {
            $this->dealService->moveDealToStage($ws, $params['id'], $stageId, $this->user()->id, $request->server['REMOTE_ADDR'] ?? null);
            return $this->json(['ok' => true]);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }
}
