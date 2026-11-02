<?php

declare(strict_types=1);

namespace Vendre\Crm\Domain\Entities;

/**
 * Domain User entity.
 *
 * A CRM user is distinct from a WordPress user. Katteb maps this to
 * WordPress user IDs during integration.
 */
class User
{
    public function __construct(
        public readonly string $id,
        public readonly string $email,
        public readonly string $passwordHash,
        public readonly string $name,
        public readonly string $role,
        public readonly bool $isActive,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt = null,
    ) {}
}
