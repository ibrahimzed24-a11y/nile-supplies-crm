<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Auth;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\Entities\Workspace;
use Vendre\Crm\Domain\RepositoryInterfaces\PermissionRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;

/**
 * Standalone permission implementation (development).
 *
 * Katteb: replace with a WordPress capabilities adapter (current_user_can,
 * map_meta_cap, user roles) when porting to WordPress. Keep the same
 * PermissionRepositoryInterface contract.
 */
class PermissionRepository implements PermissionRepositoryInterface
{
    // Actions allowed per role within a workspace.
    private const ROLE_ACTIONS = [
        'owner' => ['*'],
        'admin' => ['*'],
        'manager' => ['view', 'create', 'edit', 'delete', 'convert', 'import', 'export'],
        'sales' => ['view', 'create', 'edit', 'convert'],
        'view_only' => ['view'],
    ];

    public function __construct(private Database $db) {}

    public function can(User $user, string $action, string $resource, ?Workspace $workspace = null): bool
    {
        $role = $this->roleFor($user, $workspace);
        if ($role === null) {
            return false;
        }
        $allowed = self::ROLE_ACTIONS[$role] ?? [];
        if (in_array('*', $allowed, true)) {
            return true;
        }
        return in_array($action, $allowed, true);
    }

    public function workspacesFor(User $user): array
    {
        $rows = $this->db->query(
            'SELECT w.* FROM `workspaces` w JOIN `workspace_members` wm ON wm.`workspace_id` = w.`id` WHERE wm.`user_id` = ? AND w.`is_active` = 1',
            [$user->id]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = new Workspace(
                $row['id'],
                $row['name'],
                $row['slug'],
                $row['code'],
                (bool) $row['is_active'],
                new \DateTimeImmutable($row['created_at']),
                $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
            );
        }
        return $out;
    }

    public function roleIn(User $user, Workspace $workspace): ?string
    {
        $row = $this->db->queryFirst(
            'SELECT `role` FROM `workspace_members` WHERE `workspace_id` = ? AND `user_id` = ? LIMIT 1',
            [$workspace->id, $user->id]
        );
        return $row === null ? null : $row['role'];
    }

    private function roleFor(User $user, ?Workspace $workspace): ?string
    {
        if ($workspace === null) {
            return null;
        }
        return $this->roleIn($user, $workspace);
    }
}
