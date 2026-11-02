<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\WordPress\Roles;

/**
 * Service-level authorization: the acting user must be an active member of the
 * workspace and the role must allow the action (same table as the admin screens:
 * owner and admin everything; manager and sales view, create, edit, convert;
 * view_only only view). Checked in the service, so a direct call is as restricted
 * as a form.
 */
final class ActorPolicy
{
    /** Roles that may hand a deal to another member. */
    public const TRANSFER_ROLES = ['owner', 'admin', 'manager'];

    /**
     * @param callable(string, string): ?string $roleOf role of a user in a workspace, null for a non-member
     * @return string the actor's role
     */
    public static function authorize(callable $roleOf, string $workspaceId, ?string $userId, string $action): string
    {
        if ($userId === null || $userId === '') {
            throw new CrossWorkspaceAccessException('You are not a member of this workspace.');
        }
        $role = $roleOf($workspaceId, $userId);
        if ($role === null || $role === '') {
            throw new CrossWorkspaceAccessException('You are not a member of this workspace.');
        }
        if (!Roles::allows($role, $action)) {
            throw new ActionNotAllowedException(sprintf('Your role (%s) does not allow this action (%s).', $role, $action));
        }
        return $role;
    }
}
