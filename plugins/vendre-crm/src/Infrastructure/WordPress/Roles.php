<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\WordPress;

/**
 * The five VENDRE roles and their WordPress capabilities.
 * A workspace role must allow the action AND the WP user must hold the capability.
 */
final class Roles
{
    public const ROLES = ['owner', 'admin', 'manager', 'sales', 'view_only'];

    private const ACTIONS = [
        'owner' => ['*'],
        'admin' => ['*'],
        'manager' => ['view', 'create', 'edit', 'delete', 'convert', 'import', 'export'],
        'sales' => ['view', 'create', 'edit', 'convert'],
        'view_only' => ['view'],
    ];

    private const CAPS = [
        'view' => 'vendre_read',
        'create' => 'vendre_create',
        'edit' => 'vendre_edit',
        'delete' => 'vendre_delete',
        'convert' => 'vendre_convert',
        'import' => 'vendre_import',
        'export' => 'vendre_export',
    ];

    private const LABELS = [
        'owner' => 'VENDRE Owner',
        'admin' => 'VENDRE Admin',
        'manager' => 'VENDRE Manager',
        'sales' => 'VENDRE Sales',
        'view_only' => 'VENDRE View-only',
    ];

    public static function allows(string $role, string $action): bool
    {
        $allowed = self::ACTIONS[$role] ?? [];
        return in_array('*', $allowed, true) || in_array($action, $allowed, true);
    }

    /** Unknown actions need the workspace-management capability (owner/admin only). */
    public static function capFor(string $action): string
    {
        return self::CAPS[$action] ?? 'vendre_manage_workspaces';
    }

    /** @return array<string, bool> */
    public static function capsFor(string $role): array
    {
        $caps = ['read' => true];
        foreach (self::CAPS as $action => $cap) {
            if (self::allows($role, $action)) {
                $caps[$cap] = true;
            }
        }
        if ($role === 'owner' || $role === 'admin') {
            $caps['vendre_manage_workspaces'] = true;
        }
        if ($role === 'owner') {
            $caps['vendre_manage_members'] = true;
        }
        return $caps;
    }

    /** Adds the roles and capabilities. Never removes a role or a user. */
    public static function install(): void
    {
        foreach (self::ROLES as $role) {
            $wpRole = get_role('vendre_' . $role) ?? add_role('vendre_' . $role, self::LABELS[$role], []);
            if ($wpRole === null) {
                continue;
            }
            foreach (self::capsFor($role) as $cap => $grant) {
                $wpRole->add_cap($cap, $grant);
            }
        }
        $administrator = get_role('administrator');
        if ($administrator !== null) {
            foreach (self::capsFor('owner') as $cap => $grant) {
                $administrator->add_cap($cap, $grant);
            }
        }
    }

    public static function fromWpUser(object $wpUser): string
    {
        $roles = (array) ($wpUser->roles ?? []);
        foreach (self::ROLES as $role) {
            if (in_array('vendre_' . $role, $roles, true)) {
                return $role;
            }
        }
        return 'view_only';
    }
}
