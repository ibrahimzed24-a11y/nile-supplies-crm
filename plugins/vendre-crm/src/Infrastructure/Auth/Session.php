<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Auth;

/**
 * Session wrapper with workspace context.
 *
 * Katteb: when porting to WordPress, replace $_SESSION reads/writes with
 * WordPress user meta / transients, preserving the same get()/set()
 * contract. The workspace_id stored here is the current active workspace.
 */
class Session
{
    private bool $started = false;

    public function __construct(private array $config = [])
    {
    }

    public function start(): void
    {
        if ($this->started) {
            return;
        }
        if (session_status() === PHP_SESSION_NONE) {
            $ini = [
                'session.name' => $this->config['name'] ?? 'vendre_session',
                'session.cookie_httponly' => '1',
                'session.cookie_samesite' => $this->config['samesite'] ?? 'Lax',
                'session.cookie_secure' => $this->config['secure'] ?? '0',
                'session.use_strict_mode' => '1',
                'session.gc_maxlifetime' => (string) ($this->config['lifetime'] ?? 3600),
            ];
            foreach ($ini as $key => $value) {
                ini_set($key, $value);
            }
            session_start();
        }
        $this->started = true;
    }

    public function regenerate(bool $deleteOld = true): void
    {
        $this->start();
        session_regenerate_id($deleteOld);
    }

    public function set(string $key, mixed $value): void
    {
        $this->start();
        $_SESSION[$key] = $value;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->start();
        return $_SESSION[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        $this->start();
        return isset($_SESSION[$key]);
    }

    public function remove(string $key): void
    {
        $this->start();
        unset($_SESSION[$key]);
    }

    public function flush(): void
    {
        $this->start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'] ?? '/',
                $params['domain'] ?? '',
                $params['secure'] ?? false,
                true // httponly
            );
        }
        session_destroy();
    }

    public function id(): string
    {
        $this->start();
        return session_id();
    }

    /**
     * Current active workspace id, or null.
     */
    public function workspaceId(): ?string
    {
        return $this->get('vendre_workspace_id');
    }

    public function setWorkspaceId(?string $workspaceId): void
    {
        $this->set('vendre_workspace_id', $workspaceId);
    }

    /**
     * The authenticated User id, or null.
     */
    public function userId(): ?string
    {
        return $this->get('vendre_user_id');
    }

    public function setUserId(?string $userId): void
    {
        $this->set('vendre_user_id', $userId);
    }
}
