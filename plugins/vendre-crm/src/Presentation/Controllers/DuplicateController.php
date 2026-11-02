<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\DuplicateDetectionService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class DuplicateController extends Controller
{
    public function __construct(
        private DuplicateDetectionService $duplicateService,
        AuthService $auth,
        Csrf $csrf,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function index(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $pending = $this->duplicateService->listPending($ws);
        return $this->view('duplicates/index.php', [
            'page_title' => 'Duplicate Matches', 'pending' => $pending,
        ]);
    }

    public function resolve(Request $request, array $params): Response
    {
        $this->verifyCsrf($request);
        $ws = $this->requireWorkspace();
        $status = $this->input($request, 'status', 'dismissed');
        $reviewedBy = $this->user()->id;
        $this->duplicateService->resolveDuplicate($ws, $params['id'], $status, $reviewedBy, $request->server['REMOTE_ADDR'] ?? null);
        return $this->redirect('/duplicates', 'Duplicate match updated.');
    }
}
