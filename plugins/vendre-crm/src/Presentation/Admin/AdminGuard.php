<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\Entities\Workspace;
use Vendre\Crm\Domain\RepositoryInterfaces\PermissionRepositoryInterface;

/**
 * Every admin screen and form handler goes through this guard.
 * The workspace always comes from the user's session, never from the request,
 * and it must be one the user is an active member of.
 */
final class AdminGuard
{
    public const NONCE_FIELD = '_vendre_nonce';

    /** @param \Closure(string, string): bool $verifyNonce (nonce, action) */
    public function __construct(
        private PermissionRepositoryInterface $permissions,
        private \Closure $verifyNonce,
    ) {
    }

    public function workspace(User $user, ?string $workspaceId, string $action, string $resource): Workspace
    {
        if ($workspaceId === null || $workspaceId === '') {
            throw new AccessDeniedException('No active workspace.');
        }
        foreach ($this->permissions->workspacesFor($user) as $workspace) {
            if ($workspace instanceof Workspace && $workspace->id === $workspaceId) {
                if (!$this->allows($user, $workspace, $action, $resource)) {
                    throw new AccessDeniedException('Not allowed in this workspace.');
                }
                return $workspace;
            }
        }
        throw new AccessDeniedException('Not a member of this workspace.');
    }

    public function allows(User $user, Workspace $workspace, string $action, string $resource): bool
    {
        return $workspace->isActive && $this->permissions->can($user, $action, $resource, $workspace);
    }

    /** @param array<string, mixed> $post */
    public function verifyNonce(array $post, string $action): void
    {
        $nonce = $post[self::NONCE_FIELD] ?? null;
        if (!is_string($nonce) || $nonce === '' || !($this->verifyNonce)($nonce, $action)) {
            throw new AccessDeniedException('Invalid or expired form token.');
        }
    }
}
