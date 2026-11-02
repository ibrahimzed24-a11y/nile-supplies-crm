<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class WorkspaceController extends Controller
{
    public function __construct(
        AuthService $auth,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
        private \Vendre\Crm\Infrastructure\Persistence\Database $db,
        Csrf $csrf,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function index(Request $request): Response
    {
        $this->user();
        $user = $this->auth->currentUser();
        if ($user === null) {
            return $this->redirect('/login');
        }
        // Workspaces the user is a member of
        $rows = $this->db->query(
            'SELECT w.* FROM `workspaces` w JOIN `workspace_members` wm ON wm.`workspace_id` = w.`id` WHERE wm.`user_id` = ? AND w.`is_active` = 1 ORDER BY w.`name` ASC',
            [$user->id]
        );
        return $this->view('workspaces.php', ['page_title' => 'Workspaces', 'workspaces' => $rows]);
    }

    public function switchWorkspace(Request $request): Response
    {
        $this->verifyCsrf($request);
        $workspaceId = $this->input($request, 'workspace_id', '');
        if ($workspaceId === '') {
            return $this->redirect('/workspaces', 'Please select a workspace.');
        }

        // Verify the user is a member of this workspace.
        $user = $this->auth->currentUser();
        if ($user === null) {
            return $this->redirect('/login');
        }
        $member = $this->db->queryFirst(
            'SELECT 1 FROM `workspace_members` WHERE `workspace_id` = ? AND `user_id` = ? LIMIT 1',
            [$workspaceId, $user->id]
        );
        if ($member === null) {
            return $this->redirect('/workspaces', 'You are not a member of that workspace.');
        }

        $this->session->setWorkspaceId($workspaceId);
        return $this->redirect('/', 'Workspace switched.');
    }
}
