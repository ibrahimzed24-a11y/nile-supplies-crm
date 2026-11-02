<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Container;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\RepositoryInterfaces\AuthRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\PermissionRepositoryInterface;
use Vendre\Crm\Infrastructure\Auth\Session;
use Vendre\Crm\Infrastructure\Security\Csrf;
use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

/**
 * Application service for authentication.
 *
 * Keeps authentication logic out of controllers. Katteb: replace the
 * AuthRepositoryInterface implementation with a WordPress adapter.
 */
class AuthService
{
    public function __construct(
        private AuthRepositoryInterface $authRepo,
        private PermissionRepositoryInterface $permissionRepo,
        private Session $session,
        private Csrf $csrf,
    ) {}

    public function login(Request $request, string $email, string $password): array
    {
        $errors = [];

        $user = $this->authRepo->findByEmail($email);
        if ($user === null) {
            $errors[] = 'Invalid email or password.';
            return ['ok' => false, 'errors' => $errors];
        }

        if (!$user->isActive) {
            $errors[] = 'Account is inactive.';
            return ['ok' => false, 'errors' => $errors];
        }

        if (!$this->authRepo->verifyPassword($user, $password)) {
            $errors[] = 'Invalid email or password.';
            return ['ok' => false, 'errors' => $errors];
        }

        $this->session->regenerate(true);
        $this->session->setUserId($user->id);
        $this->session->set('vendre_user_email', $user->email);
        $this->session->set('vendre_user_name', $user->name);
        $this->session->set('vendre_user_role', $user->role);

        return ['ok' => true, 'user' => $user];
    }

    public function logout(): void
    {
        $this->session->flush();
    }

    public function currentUser(): ?User
    {
        $userId = $this->session->userId();
        if ($userId === null) {
            return null;
        }
        return $this->authRepo->findById($userId);
    }

    public function isAuthenticated(): bool
    {
        return $this->session->userId() !== null;
    }

    public function requireAuthentication(): ?User
    {
        $user = $this->currentUser();
        if ($user === null) {
            throw new \DomainException('Authentication required.');
        }
        return $user;
    }

    /**
     * Authorize an action on a resource within the current workspace.
     * Throws \DomainException if not authorized.
     */
    public function authorize(string $action, string $resource, ?string $workspaceId = null): User
    {
        $user = $this->requireAuthentication();
        $wsId = $workspaceId ?? $this->session->workspaceId();
        if ($wsId === null) {
            throw new \DomainException('No workspace context.');
        }

        // Build a lightweight workspace for permission checking.
        $workspace = new \Vendre\Crm\Domain\Entities\Workspace(
            $wsId,
            '',
            '',
            '',
            true,
            new \DateTimeImmutable()
        );

        if (!$this->permissionRepo->can($user, $action, $resource, $workspace)) {
            throw new \DomainException(sprintf('Unauthorized: cannot %s on %s.', $action, $resource));
        }

        return $user;
    }

    public function csrfToken(): string
    {
        return $this->csrf->generate();
    }

    public function verifyCsrf(string $token): bool
    {
        return $this->csrf->verify($token);
    }
}
