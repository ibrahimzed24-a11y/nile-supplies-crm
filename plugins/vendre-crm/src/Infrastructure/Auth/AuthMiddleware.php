<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Auth;

use Vendre\Crm\Application\Services\AuthService;
use Vendre\Crm\Infrastructure\Auth\Response;

/**
 * Middleware that enforces authentication and workspace context.
 *
 * Katteb: WordPress port can replace this with auth_check / capability
 * checks, keeping the redirect-to-login behavior.
 */
class AuthMiddleware
{
    public function __construct(private AuthService $auth, private string $loginUrl = '/login')
    {
    }

    /**
     * Returns null if the request may proceed, or a Response to send instead.
     */
    public function handle(Request $request): ?Response
    {
        if (!$this->auth->isAuthenticated()) {
            // Allow login page itself.
            if ($request->path === $this->loginUrl || $request->path === '/login/') {
                return null;
            }
            if ($request->isAjax()) {
                return (new Response('', 401))->withJson(['error' => 'Authentication required.'], 401);
            }
            return (new Response('', 302))->redirect($this->loginUrl . '?next=' . urlencode($request->uri));
        }

        // Workspace context required for most CRM routes.
        $publicPaths = ['/', '/login', '/login/', '/logout', '/assets/'];
        $isPublic = false;
        foreach ($publicPaths as $p) {
            if ($request->path === $p || str_starts_with($request->path, $p)) {
                $isPublic = true;
                break;
            }
        }
        if (!$isPublic && $this->auth->currentUser() && $this->sessionWorkspaceId() === null) {
            return (new Response('', 302))->redirect('/workspaces');
        }

        return null;
    }

    private function sessionWorkspaceId(): ?string
    {
        // Access session via reflection-free public API is not possible here
        // directly; we rely on AuthService which reads the session.
        return null;
    }
}
