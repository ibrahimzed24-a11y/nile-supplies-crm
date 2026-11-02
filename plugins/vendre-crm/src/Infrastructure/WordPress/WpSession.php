<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\WordPress;

use Vendre\Crm\Infrastructure\Auth\Session;

/**
 * Session on WordPress: identity comes from the WP login cookie, values live in user meta.
 * The active workspace is re-checked against membership on every read; it is never taken
 * from request input without that check.
 */
class WpSession extends Session
{
    private const META_BAG = 'vendre_session';
    private const META_WORKSPACE = 'vendre_active_workspace';

    public function __construct(private WpPermissionRepository $permissions)
    {
        parent::__construct([]);
    }

    public function start(): void {}

    public function regenerate(bool $deleteOld = true): void {}

    public function set(string $key, mixed $value): void
    {
        $uid = $this->uid();
        if ($uid === 0) {
            return;
        }
        $bag = $this->bag();
        $bag[$key] = $value;
        update_user_meta($uid, self::META_BAG, $bag);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->bag()[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return isset($this->bag()[$key]);
    }

    public function remove(string $key): void
    {
        $bag = $this->bag();
        unset($bag[$key]);
        if ($this->uid() !== 0) {
            update_user_meta($this->uid(), self::META_BAG, $bag);
        }
    }

    public function flush(): void
    {
        if ($this->uid() !== 0) {
            delete_user_meta($this->uid(), self::META_BAG);
            delete_user_meta($this->uid(), self::META_WORKSPACE);
        }
    }

    public function id(): string
    {
        return (string) wp_get_session_token();
    }

    public function workspaceId(): ?string
    {
        $uid = $this->uid();
        if ($uid === 0) {
            return null;
        }
        $workspaceId = (string) get_user_meta($uid, self::META_WORKSPACE, true);
        if ($workspaceId === '' || !$this->permissions->isMember((string) $uid, $workspaceId)) {
            return null;
        }
        return $workspaceId;
    }

    public function setWorkspaceId(?string $workspaceId): void
    {
        $uid = $this->uid();
        if ($uid === 0) {
            throw new \DomainException('Not signed in.');
        }
        if ($workspaceId === null) {
            delete_user_meta($uid, self::META_WORKSPACE);
            return;
        }
        if (!$this->permissions->isMember((string) $uid, $workspaceId)) {
            throw new \DomainException('You are not a member of this workspace.');
        }
        update_user_meta($uid, self::META_WORKSPACE, $workspaceId);
    }

    public function userId(): ?string
    {
        $uid = $this->uid();
        return $uid === 0 ? null : (string) $uid;
    }

    /** Identity is set by the WordPress login, not by the CRM. */
    public function setUserId(?string $userId): void {}

    private function uid(): int
    {
        return (int) get_current_user_id();
    }

    /** @return array<string, mixed> */
    private function bag(): array
    {
        $uid = $this->uid();
        $bag = $uid === 0 ? [] : get_user_meta($uid, self::META_BAG, true);
        return is_array($bag) ? $bag : [];
    }
}
