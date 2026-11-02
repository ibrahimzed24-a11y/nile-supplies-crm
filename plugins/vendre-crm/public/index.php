<?php

declare(strict_types=1);

/**
 * VENDRE CRM - Front controller.
 *
 * All requests route through here. Katteb: WordPress port can replace this
 * with WordPress page templates / admin menu callbacks that bootstrap the
 * same Container and call $router->dispatch().
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Vendre\Crm\Container;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;
use Vendre\Crm\Routing\Router;

$config = require __DIR__ . '/../../config/app.php';

$container = new Container();

// Database
$container->set('db', function (Container $c) use ($config) {
    return new \Vendre\Crm\Infrastructure\Persistence\Database($config['database']);
});

// Session & CSRF
$container->set('session', function () use ($config) {
    return new \Vendre\Crm\Infrastructure\Auth\Session($config['session']);
});
$container->set('csrf', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Security\Csrf($c->get('session'));
});

// Auth
$container->set('auth_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\UserRepository($c->get('db'));
});
$container->set('permission_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Auth\PermissionRepository($c->get('db'));
});
$container->set('auth', function (Container $c) {
    return new \Vendre\Crm\Application\Services\AuthService(
        $c->get('auth_repo'),
        $c->get('permission_repo'),
        $c->get('session'),
        $c->get('csrf')
    );
});

// Repositories
$container->set('org_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\OrganizationRepository($c->get('db'));
});
$container->set('contact_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\ContactRepository($c->get('db'));
});
$container->set('lead_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\LeadRepository($c->get('db'));
});
$container->set('deal_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\DealRepository($c->get('db'));
});
$container->set('stage_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\PipelineStageRepository($c->get('db'));
});
$container->set('activity_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\ActivityRepository($c->get('db'));
});
$container->set('task_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\TaskRepository($c->get('db'));
});
$container->set('note_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\NoteRepository($c->get('db'));
});
$container->set('research_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\ResearchRecordRepository($c->get('db'));
});
$container->set('duplicate_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\DuplicateMatchRepository($c->get('db'));
});
$container->set('audit_repo', function (Container $c) {
    return new \Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository($c->get('db'));
});

// Services
$container->set('org_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\OrganizationService($c->get('org_repo'), $c->get('audit_repo'), $c->get('session'));
});
$container->set('contact_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\ContactService($c->get('contact_repo'), $c->get('audit_repo'));
});
$container->set('lead_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\LeadService($c->get('lead_repo'), $c->get('deal_repo'), $c->get('audit_repo'), $c->get('db'));
});
$container->set('deal_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\DealService($c->get('deal_repo'), $c->get('audit_repo'));
});
$container->set('stage_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\PipelineStageService($c->get('stage_repo'), $c->get('audit_repo'));
});
$container->set('activity_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\ActivityService($c->get('activity_repo'), $c->get('audit_repo'));
});
$container->set('task_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\TaskService($c->get('task_repo'), $c->get('audit_repo'));
});
$container->set('research_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\ResearchService($c->get('research_repo'), $c->get('audit_repo'));
});
$container->set('duplicate_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\DuplicateDetectionService($c->get('org_repo'), $c->get('contact_repo'), $c->get('duplicate_repo'));
});
$container->set('search_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\GlobalSearchService($c->get('org_repo'), $c->get('contact_repo'), $c->get('lead_repo'), $c->get('deal_repo'));
});
$container->set('dashboard_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\DashboardService($c->get('org_repo'), $c->get('lead_repo'), $c->get('deal_repo'), $c->get('task_repo'), $c->get('activity_repo'));
});
$container->set('report_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\ReportingService($c->get('lead_repo'), $c->get('deal_repo'), $c->get('task_repo'), $c->get('activity_repo'));
});
$container->set('csv_service', function (Container $c) {
    return new \Vendre\Crm\Application\Services\CsvService($c->get('org_repo'), $c->get('contact_repo'), $c->get('lead_repo'), $c->get('deal_repo'));
});

// Controllers
$container->set('home_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\HomeController($c->get('dashboard_service'), $c->get('task_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('auth_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\AuthController($c->get('auth'), $c->get('session'), $c->get('csrf'));
});
$container->set('workspace_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\WorkspaceController($c->get('auth'), $c->get('session'), $c->get('db'), $c->get('csrf'));
});
$container->set('org_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\OrganizationController($c->get('org_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('contact_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\ContactController($c->get('contact_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('lead_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\LeadController($c->get('lead_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('deal_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\DealController($c->get('deal_service'), $c->get('stage_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('pipeline_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\PipelineController($c->get('deal_service'), $c->get('stage_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('activity_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\ActivityController($c->get('activity_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('task_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\TaskController($c->get('task_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('research_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\ResearchController($c->get('research_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('duplicate_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\DuplicateController($c->get('duplicate_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('search_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\SearchController($c->get('search_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});
$container->set('csv_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\CsvController(
        $c->get('csv_service'),
        $c->get('org_service'),
        $c->get('contact_service'),
        $c->get('lead_service'),
        $c->get('deal_service'),
        $c->get('auth'),
        $c->get('csrf'),
        $c->get('session')
    );
});
$container->set('report_controller', function (Container $c) {
    return new \Vendre\Crm\Presentation\Controllers\ReportController($c->get('report_service'), $c->get('auth'), $c->get('csrf'), $c->get('session'));
});

$router = new Router();

// Auth routes
$router->get('/login', fn($r, $p) => $container->get('auth_controller')->login($r), 'login');
$router->post('/login', fn($r, $p) => $container->get('auth_controller')->postLogin($r), 'login_post');
$router->get('/logout', fn($r, $p) => $container->get('auth_controller')->logout($r), 'logout');

// Workspace routes
$router->get('/workspaces', fn($r, $p) => $container->get('workspace_controller')->index($r), 'workspaces');
$router->post('/workspaces/switch', fn($r, $p) => $container->get('workspace_controller')->switchWorkspace($r), 'workspace_switch');

// Dashboard
$router->get('/', fn($r, $p) => $container->get('home_controller')->index($r), 'dashboard');

// Organizations
$router->get('/organizations', fn($r, $p) => $container->get('org_controller')->index($r), 'organizations');
$router->get('/organizations/create', fn($r, $p) => $container->get('org_controller')->createForm($r), 'organization_create_form');
$router->post('/organizations', fn($r, $p) => $container->get('org_controller')->store($r), 'organization_store');
$router->get('/organizations/{id}', fn($r, $p) => $container->get('org_controller')->show($r, $p), 'organization_show');
$router->get('/organizations/{id}/edit', fn($r, $p) => $container->get('org_controller')->editForm($r, $p), 'organization_edit_form');
$router->post('/organizations/{id}', fn($r, $p) => $container->get('org_controller')->update($r, $p), 'organization_update');
$router->post('/organizations/{id}/delete', fn($r, $p) => $container->get('org_controller')->delete($r, $p), 'organization_delete');

// Contacts
$router->get('/contacts', fn($r, $p) => $container->get('contact_controller')->index($r), 'contacts');
$router->get('/contacts/create', fn($r, $p) => $container->get('contact_controller')->createForm($r), 'contact_create_form');
$router->post('/contacts', fn($r, $p) => $container->get('contact_controller')->store($r), 'contact_store');
$router->get('/contacts/{id}', fn($r, $p) => $container->get('contact_controller')->show($r, $p), 'contact_show');
$router->get('/contacts/{id}/edit', fn($r, $p) => $container->get('contact_controller')->editForm($r, $p), 'contact_edit_form');
$router->post('/contacts/{id}', fn($r, $p) => $container->get('contact_controller')->update($r, $p), 'contact_update');
$router->post('/contacts/{id}/delete', fn($r, $p) => $container->get('contact_controller')->delete($r, $p), 'contact_delete');

// Leads
$router->get('/leads', fn($r, $p) => $container->get('lead_controller')->index($r), 'leads');
$router->get('/leads/create', fn($r, $p) => $container->get('lead_controller')->createForm($r), 'lead_create_form');
$router->post('/leads', fn($r, $p) => $container->get('lead_controller')->store($r), 'lead_store');
$router->get('/leads/{id}', fn($r, $p) => $container->get('lead_controller')->show($r, $p), 'lead_show');
$router->get('/leads/{id}/edit', fn($r, $p) => $container->get('lead_controller')->editForm($r, $p), 'lead_edit_form');
$router->post('/leads/{id}', fn($r, $p) => $container->get('lead_controller')->update($r, $p), 'lead_update');
$router->post('/leads/{id}/delete', fn($r, $p) => $container->get('lead_controller')->delete($r, $p), 'lead_delete');
$router->post('/leads/{id}/convert', fn($r, $p) => $container->get('lead_controller')->convert($r, $p), 'lead_convert');

// Deals
$router->get('/deals', fn($r, $p) => $container->get('deal_controller')->index($r), 'deals');
$router->get('/deals/create', fn($r, $p) => $container->get('deal_controller')->createForm($r), 'deal_create_form');
$router->post('/deals', fn($r, $p) => $container->get('deal_controller')->store($r), 'deal_store');
$router->get('/deals/{id}', fn($r, $p) => $container->get('deal_controller')->show($r, $p), 'deal_show');
$router->get('/deals/{id}/edit', fn($r, $p) => $container->get('deal_controller')->editForm($r, $p), 'deal_edit_form');
$router->post('/deals/{id}', fn($r, $p) => $container->get('deal_controller')->update($r, $p), 'deal_update');
$router->post('/deals/{id}/delete', fn($r, $p) => $container->get('deal_controller')->delete($r, $p), 'deal_delete');
$router->post('/deals/{id}/stage', fn($r, $p) => $container->get('deal_controller')->moveStage($r, $p), 'deal_move_stage');

// Pipeline stages
$router->get('/pipeline/stages', fn($r, $p) => $container->get('pipeline_controller')->stages($r), 'pipeline_stages');
$router->post('/pipeline/stages', fn($r, $p) => $container->get('pipeline_controller')->storeStage($r), 'pipeline_stage_store');
$router->post('/pipeline/stages/{id}', fn($r, $p) => $container->get('pipeline_controller')->updateStage($r, $p), 'pipeline_stage_update');
$router->post('/pipeline/stages/{id}/delete', fn($r, $p) => $container->get('pipeline_controller')->deleteStage($r, $p), 'pipeline_stage_delete');
$router->get('/pipeline/kanban', fn($r, $p) => $container->get('pipeline_controller')->kanban($r), 'pipeline_kanban');
$router->post('/pipeline/seed', fn($r, $p) => $container->get('pipeline_controller')->seed($r), 'pipeline_seed');

// Activities
$router->get('/activities', fn($r, $p) => $container->get('activity_controller')->index($r), 'activities');
$router->post('/activities', fn($r, $p) => $container->get('activity_controller')->store($r), 'activity_store');
$router->post('/activities/{id}/delete', fn($r, $p) => $container->get('activity_controller')->delete($r, $p), 'activity_delete');

// Tasks
$router->get('/tasks', fn($r, $p) => $container->get('task_controller')->index($r), 'tasks');
$router->post('/tasks', fn($r, $p) => $container->get('task_controller')->store($r), 'task_store');
$router->post('/tasks/{id}', fn($r, $p) => $container->get('task_controller')->update($r, $p), 'task_update');
$router->post('/tasks/{id}/delete', fn($r, $p) => $container->get('task_controller')->delete($r, $p), 'task_delete');

// Research
$router->get('/research', fn($r, $p) => $container->get('research_controller')->index($r), 'research');
$router->post('/research', fn($r, $p) => $container->get('research_controller')->store($r), 'research_store');
$router->post('/research/{id}/delete', fn($r, $p) => $container->get('research_controller')->delete($r, $p), 'research_delete');

// Duplicates
$router->get('/duplicates', fn($r, $p) => $container->get('duplicate_controller')->index($r), 'duplicates');
$router->post('/duplicates/{id}/resolve', fn($r, $p) => $container->get('duplicate_controller')->resolve($r, $p), 'duplicate_resolve');

// Search
$router->get('/search', fn($r, $p) => $container->get('search_controller')->search($r), 'search');

// CSV
$router->get('/csv/import', fn($r, $p) => $container->get('csv_controller')->importForm($r), 'csv_import_form');
$router->post('/csv/import', fn($r, $p) => $container->get('csv_controller')->import($r), 'csv_import');
$router->get('/csv/export/{entity}', fn($r, $p) => $container->get('csv_controller')->export($r, $p), 'csv_export');

// Reports
$router->get('/reports', fn($r, $p) => $container->get('report_controller')->index($r), 'reports');

// Assets
$router->get('/assets/{file}', fn($r, $p) => $container->get('home_controller')->asset($r, $p), 'asset');

// Run
try {
    $request = Request::fromGlobals();
    $response = $router->dispatch($request);
    if ($response === null) {
        $response = new \Vendre\Crm\Infrastructure\Auth\Response('Not Found', 404);
    }
    $response->send();
} catch (\Throwable $e) {
    $debug = !empty($config['app']['debug']);
    $body = $debug
        ? '<h1>Error</h1><pre>' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . '</pre>'
        : '<h1>An error occurred.</h1>';
    http_response_code(500);
    echo $body;
}
