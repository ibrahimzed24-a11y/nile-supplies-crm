<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Repositories;

use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Domain\RepositoryInterfaces\AuthRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;

class UserRepository extends BaseRepository implements AuthRepositoryInterface
{
    protected string $table = 'users';
    protected bool $workspaceScoped = false;
    protected string $entityClass = User::class;
    /** @var list<string> */
    protected array $columns = [
        'id', 'email', 'password_hash', 'name', 'role', 'is_active', 'created_at', 'updated_at',
    ];

    protected function buildEntity(array $row): object
    {
        return new User(
            $row['id'] ?? null,
            $row['email'],
            $row['password_hash'],
            $row['name'],
            $row['role'],
            (bool) ($row['is_active'] ?? 0),
            $row['created_at'] ? new \DateTimeImmutable($row['created_at']) : new \DateTimeImmutable(),
            $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    protected function entityToValues(object $entity): array
    {
        /** @var User $entity */
        return [
            'email' => $entity->email,
            'password_hash' => $entity->passwordHash,
            'name' => $entity->name,
            'role' => $entity->role,
            'is_active' => $entity->isActive ? 1 : 0,
            'created_at' => $entity->createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $entity->updatedAt?->format('Y-m-d H:i:s'),
        ];
    }

    public function findByEmail(string $email): ?User
    {
        $row = $this->db->queryFirst('SELECT * FROM `users` WHERE `email` = ? LIMIT 1', [$email]);
        return $row === null ? null : $this->buildEntity($row);
    }

    public function findById(string $userId): ?User
    {
        return parent::findById($userId);
    }

    public function verifyPassword(User $user, string $password): bool
    {
        return password_verify($password, $user->passwordHash);
    }

    public function createUser(array $data): User
    {
        $entity = new User(
            null,
            $data['email'],
            password_hash($data['password'], PASSWORD_DEFAULT),
            $data['name'],
            $data['role'] ?? 'sales',
            true,
            new \DateTimeImmutable(),
        );
        $id = $this->save($entity);
        $created = $this->findById($id);
        if ($created === null) {
            throw new \RuntimeException('Failed to create user.');
        }
        return $created;
    }

    public function updateUser(User $user, array $data): void
    {
        $values = [];
        if (isset($data['email'])) {
            $values['email'] = $data['email'];
        }
        if (isset($data['name'])) {
            $values['name'] = $data['name'];
        }
        if (isset($data['role'])) {
            $values['role'] = $data['role'];
        }
        if (isset($data['is_active'])) {
            $values['is_active'] = $data['is_active'] ? 1 : 0;
        }
        if (isset($data['password'])) {
            $values['password_hash'] = password_hash($data['password'], PASSWORD_DEFAULT);
        }
        if ($values === []) {
            return;
        }
        $sets = [];
        $params = [];
        foreach ($values as $col => $val) {
            $sets[] = '`' . $col . '` = ?';
            $params[] = $val;
        }
        $params[] = $user->id;
        $this->db->execute('UPDATE `' . $this->table . '` SET ' . implode(', ', $sets) . ' WHERE `id` = ?', $params);
    }

    public function deleteUser(string $userId): void
    {
        // Refused with DeletionBlockedException while records still point at the user.
        $this->db->deleteUser($userId);
    }
}
