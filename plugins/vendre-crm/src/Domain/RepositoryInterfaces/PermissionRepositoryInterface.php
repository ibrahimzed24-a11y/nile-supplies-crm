<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\Entities\Workspace;

/**
 * Authorization / permission interface.
 *
 * Katteb: implement a WordPress capabilities adapter against this
 * interface when porting (current_user_can, map_meta_cap).
 */
interface PermissionRepositoryInterface
{
    /**
     * Check whether the user can perform $action on $resource within
     * $workspace. Returns true/false.
     */
    public function can(User $user, string $action, string $resource, ?Workspace $workspace = null): bool;

    /**
     * Return the list of workspaces the user is a member of.
     * @return list<Workspace>
     */
    public function workspacesFor(User $user): array;

    /**
     * Return the user's role within a workspace.
     */
    public function roleIn(User $user, Workspace $workspace): ?string;
}
