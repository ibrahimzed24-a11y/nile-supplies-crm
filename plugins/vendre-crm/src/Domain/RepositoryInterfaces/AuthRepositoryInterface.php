<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\RepositoryInterfaces;

use Vendre\Crm\Domain\Entities\User;

/**
 * Authentication repository interface.
 *
 * Katteb: implement a WordPress authentication adapter against this
 * interface when porting to WordPress (wp_authenticate, wp_get_current_user).
 */
interface AuthRepositoryInterface
{
    public function findByEmail(string $email): ?User;
    public function findById(string $userId): ?User;
    public function verifyPassword(User $user, string $password): bool;
    public function createUser(array $data): User;
    public function updateUser(User $user, array $data): void;
    public function deleteUser(string $userId): void;
}
