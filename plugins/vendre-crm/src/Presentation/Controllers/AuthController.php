<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\AuthService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

class AuthController extends Controller
{
    public function __construct(
        AuthService $auth,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
        Csrf $csrf,
    ) {
        parent::__construct($auth, $csrf, $session);
    }

    public function login(Request $request): Response
    {
        // If already authenticated, redirect to dashboard or workspace picker.
        if ($this->auth->isAuthenticated()) {
            $ws = $this->session->workspaceId();
            return $this->redirect($ws === null ? '/workspaces' : '/');
        }
        return $this->view('login.php', ['page_title' => 'Sign in']);
    }

    public function postLogin(Request $request): Response
    {
        $this->verifyCsrf($request);
        $email = $this->input($request, 'email', '');
        $password = $this->input($request, 'password', '');

        $result = $this->auth->login($request, $email, $password);
        if (!$result['ok']) {
            return $this->view('login.php', [
                'page_title' => 'Sign in',
                'errors' => $result['errors'],
                'email' => $email,
            ]);
        }

        $next = $this->input($request, 'next', '');
        $ws = $this->session->workspaceId();
        $target = $next !== '' ? $next : ($ws === null ? '/workspaces' : '/');
        return $this->redirect($target, 'Welcome back.');
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout();
        return $this->redirect('/login', 'Signed out.');
    }
}
