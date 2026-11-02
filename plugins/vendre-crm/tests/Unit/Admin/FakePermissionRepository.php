<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Unit\Admin;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\Entities\Workspace;
use Vendre\Crm\Domain\RepositoryInterfaces\PermissionRepositoryInterface;
use Vendre\Crm\Infrastructure\WordPress\Roles;

/** In-memory permissions: workspace id => VENDRE role, decided with the real Roles matrix. */
final class FakePermissionRepository implements PermissionRepositoryInterface
{
    /**
     * @param list<Workspace> $workspaces
     * @param array<string, string> $roles
     */
    public function __construct(private array $workspaces, private array $roles)
    {
    }

    public static function workspace(string $id, string $name, bool $active = true): Workspace
    {
        return new Workspace($id, $name, $id, strtoupper(substr($id, 0, 6)), $active, new \DateTimeImmutable());
    }

    public function can(User $user, string $action, string $resource, ?Workspace $workspace = null): bool
    {
        $role = $workspace === null ? null : ($this->roles[$workspace->id] ?? null);
        return $role !== null && Roles::allows($role, $action);
    }

    public function workspacesFor(User $user): array
    {
        return array_values(array_filter($this->workspaces, fn (Workspace $w): bool => isset($this->roles[$w->id])));
    }

    public function roleIn(User $user, Workspace $workspace): ?string
    {
        return $this->roles[$workspace->id] ?? null;
    }
}
