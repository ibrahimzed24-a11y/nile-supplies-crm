<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\GlobalSearchService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class SearchController extends Controller
{
    public function __construct(
        private GlobalSearchService $searchService,
        AuthService $auth,
        Csrf $csrf,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function search(Request $request): Response
    {
        $ws = $this->requireWorkspace();
        $term = $request->query('q', '');
        $results = $term !== '' ? $this->searchService->search($ws, $term) : [
            'organizations' => [], 'contacts' => [], 'leads' => [], 'deals' => [],
        ];

        return $this->view('search/index.php', [
            'page_title' => 'Search', 'term' => $term, 'results' => $results,
        ]);
    }
}
