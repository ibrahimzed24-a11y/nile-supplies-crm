<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\WordPress;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\RepositoryInterfaces\AuthRepositoryInterface;

/**
 * Authentication through WordPress. The VENDRE user id is the WP user ID as a string.
 * Passwords are never stored or hashed here: WordPress does that.
 */
class WpAuthRepository implements AuthRepositoryInterface
{
    public function __construct(private WpDatabase $db) {}

    public function current(): ?User
    {
        $wpUser = wp_get_current_user();
        return ($wpUser instanceof \WP_User && $wpUser->ID > 0) ? $this->map($wpUser) : null;
    }

    public function findByEmail(string $email): ?User
    {
        $wpUser = get_user_by('email', $email);
        return $wpUser ? $this->map($wpUser) : null;
    }

    public function findById(string $userId): ?User
    {
        if (!ctype_digit($userId)) {
            return null;
        }
        $wpUser = get_userdata((int) $userId);
        return $wpUser ? $this->map($wpUser) : null;
    }

    public function verifyPassword(User $user, string $password): bool
    {
        $result = wp_authenticate($user->email, $password);
        return !is_wp_error($result) && (string) $result->ID === $user->id;
    }

    public function createUser(array $data): User
    {
        throw new \LogicException('VENDRE users are managed in WordPress (Users screen).');
    }

    public function updateUser(User $user, array $data): void
    {
        throw new \LogicException('VENDRE users are managed in WordPress (Users screen).');
    }

    public function deleteUser(string $userId): void
    {
        throw new \LogicException('VENDRE users are managed in WordPress (Users screen).');
    }

    /** Keeps the users row that workspace_members points to (no password stored). */
    public function syncMirror(User $user): void
    {
        $this->db->execute(
            'INSERT INTO `users` (`id`, `email`, `password_hash`, `name`, `role`, `is_active`) VALUES (?, ?, ?, ?, ?, 1) '
            . 'ON DUPLICATE KEY UPDATE `email` = VALUES(`email`), `name` = VALUES(`name`), `role` = VALUES(`role`)',
            [$user->id, $user->email, '', $user->name, $user->role]
        );
    }

    private function map(object $wpUser): User
    {
        return new User(
            (string) $wpUser->ID,
            (string) $wpUser->user_email,
            '',
            (string) ($wpUser->display_name ?: $wpUser->user_login),
            Roles::fromWpUser($wpUser),
            true,
            new \DateTimeImmutable((string) ($wpUser->user_registered ?: 'now')),
        );
    }
}
