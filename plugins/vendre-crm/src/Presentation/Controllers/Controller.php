<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Controllers;

use Vendre\Crm\Application\Services\AuthService;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;
use Vendre\Crm\Infrastructure\Security\Csrf;

/**
 * Base controller. Provides view rendering, CSRF tokens, and auth helpers.
 *
 * Business logic lives in Application\Services; controllers only handle
 * HTTP input/output. Katteb: WordPress port can keep these controllers
 * or replace with admin page callbacks that call the same services.
 */
abstract class Controller
{
    protected AuthService $auth;
    protected Csrf $csrf;
    protected \Vendre\Crm\Infrastructure\Auth\Session $session;

    public function __construct(
        AuthService $auth,
        Csrf $csrf,
        \Vendre\Crm\Infrastructure\Auth\Session $session,
    ) {
        $this->auth = $auth;
        $this->csrf = $csrf;
        $this->session = $session;
    }

    /**
     * Require authentication; return current user or throw.
     */
    protected function user(): \Vendre\Crm\Domain\Entities\User
    {
        return $this->auth->requireAuthentication();
    }

    /**
     * Current workspace id or null.
     */
    protected function workspaceId(): ?string
    {
        return $this->session->workspaceId();
    }

    /**
     * Require a workspace context.
     */
    protected function requireWorkspace(): string
    {
        $ws = $this->workspaceId();
        if ($ws === null) {
            throw new \DomainException('No workspace selected.');
        }
        return $ws;
    }

    /**
     * Render a content view inside the shared layout.
     * @param array<string, mixed> $data
     */
    protected function view(string $contentView, array $data = []): Response
    {
        $data['csrf_token'] = $this->csrf->generate();
        $data['csrf_token_name'] = $this->csrf->tokenName();
        $data['user'] = $this->auth->currentUser();
        $data['workspace_id'] = $this->workspaceId();
        $data['app_name'] = 'VENDRE CRM';
        $data['flash'] = $this->session->get('vendre_flash', '');
        $this->session->remove('vendre_flash');
        $data['__content_view'] = $contentView;

        $layoutFile = __DIR__ . '/../../Views/layout.php';
        if (!file_exists($layoutFile)) {
            return new Response('Layout not found.', 500);
        }
        $contentFile = __DIR__ . '/../../Views/' . $contentView . '.php';
        if (!file_exists($contentFile)) {
            return new Response('View not found: ' . htmlspecialchars($contentView, ENT_QUOTES), 404);
        }

        // Extract data into local scope for both layout and content view.
        extract($data, EXTR_SKIP);

        ob_start();
        require $layoutFile;
        $body = ob_get_clean();

        return new Response($body, 200, 'text/html; charset=utf-8');
    }

    /**
     * Redirect with optional flash message.
     */
    protected function redirect(string $url, string $flash = '', int $status = 302): Response
    {
        if ($flash !== '') {
            $this->session->set('vendre_flash', $flash);
        }
        return (new Response('', $status))->redirect($url);
    }

    /**
     * Respond JSON.
     * @param array<string, mixed> $data
     */
    protected function json(array $data, int $status = 200): Response
    {
        return (new Response('', $status))->withJson($data);
    }

    /**
     * Validate CSRF token from request. Throws if invalid.
     */
    protected function verifyCsrf(Request $request): void
    {
        $token = $request->input($this->csrf->tokenName()) ?? $request->query($this->csrf->tokenName());
        if ($token === null || !$this->csrf->verify((string) $token)) {
            throw new \DomainException('CSRF token validation failed.');
        }
    }

    /**
     * Get a post input, trimmed.
     */
    protected function input(Request $request, string $key, mixed $default = null): mixed
    {
        $v = $request->input($key, $default);
        return is_string($v) ? trim($v) : $v;
    }
}
