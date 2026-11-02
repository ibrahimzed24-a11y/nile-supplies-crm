<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\WordPress;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\Entities\Workspace;
use Vendre\Crm\Domain\RepositoryInterfaces\PermissionRepositoryInterface;

/**
 * Authorization: the user's role in the workspace must allow the action,
 * and the WordPress user must hold the matching capability. No membership, no access.
 */
class WpPermissionRepository implements PermissionRepositoryInterface
{
    public function __construct(private WpDatabase $db) {}

    public function can(User $user, string $action, string $resource, ?Workspace $workspace = null): bool
    {
        if ($workspace === null || !ctype_digit($user->id)) {
            return false;
        }
        $role = $this->roleIn($user, $workspace);
        if ($role === null || !Roles::allows($role, $action)) {
            return false;
        }
        return user_can((int) $user->id, Roles::capFor($action));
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

    public function isMember(string $userId, string $workspaceId): bool
    {
        return $this->db->queryFirst(
            'SELECT 1 FROM `workspace_members` wm JOIN `workspaces` w ON w.`id` = wm.`workspace_id` WHERE wm.`workspace_id` = ? AND wm.`user_id` = ? AND w.`is_active` = 1 LIMIT 1',
            [$workspaceId, $userId]
        ) !== null;
    }
}
