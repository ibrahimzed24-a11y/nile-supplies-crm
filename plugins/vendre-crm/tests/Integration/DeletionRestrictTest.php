<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Domain\Entities\Organization;
use Vendre\Crm\Infrastructure\Persistence\DeletionBlockedException;
use Vendre\Crm\Infrastructure\Persistence\Repositories\OrganizationRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\UserRepository;

/**
 * Option C (RESTRICT): workspaces and users with records are never deleted.
 */
class DeletionRestrictTest extends IntegrationTestCase
{
    private function addOrganization(string $workspaceId): void
    {
        (new OrganizationRepository($this->db))->save(new Organization(
            null, $workspaceId, 'Acme Corp', null, null, null, null, null, null, null, null, null, null,
            [], $this->userId, null, new \DateTimeImmutable()
        ));
    }

    private function countRows(string $table): int
    {
        return (int) $this->db->queryFirst('SELECT COUNT(*) AS n FROM `' . $table . '`')['n'];
    }

    public function testWorkspaceWithRecordsIsNotDeleted(): void
    {
        $this->addOrganization($this->workspaceId);
        try {
            $this->db->deleteWorkspace($this->workspaceId);
            self::fail('Workspace with records was deleted.');
        } catch (DeletionBlockedException $e) {
            self::assertSame(1, $e->counts['organizations']);
            self::assertSame(1, $e->counts['workspace_members']);
            self::assertStringContainsString('organizations: 1', $e->getMessage());
        }
        self::assertSame(2, $this->countRows('workspaces'));
        self::assertSame(1, $this->countRows('organizations'));
    }

    public function testDatabaseRefusesDirectWorkspaceDelete(): void
    {
        $this->addOrganization($this->workspaceId);
        try {
            $this->db->execute('DELETE FROM `workspaces` WHERE `id` = ?', [$this->workspaceId]);
            self::fail('Database allowed deleting a workspace with records.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('FOREIGN KEY', $e->getMessage());
        }
        self::assertSame(1, $this->countRows('organizations'));
        self::assertSame(2, $this->countRows('workspace_members'));
    }

    public function testDatabaseRefusesDirectUserDelete(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->execute('DELETE FROM `users` WHERE `id` = ?', [$this->userId]);
    }

    public function testUserWithRecordsIsNotDeleted(): void
    {
        $this->addOrganization($this->workspaceId);
        try {
            (new UserRepository($this->db))->deleteUser($this->userId);
            self::fail('User with records was deleted.');
        } catch (DeletionBlockedException $e) {
            self::assertSame(2, $e->counts['workspace_members']);
            self::assertSame(1, $e->counts['organizations']);
        }
        self::assertSame(1, $this->countRows('users'));
    }

    public function testEmptyWorkspaceCanBeDeleted(): void
    {
        $this->db->execute(
            'INSERT INTO `workspaces` (`id`, `name`, `slug`, `code`, `is_active`) VALUES (?, ?, ?, ?, 1)',
            ['ws-empty', 'Empty', 'empty', 'EM']
        );
        self::assertSame(1, $this->db->deleteWorkspace('ws-empty'));
        self::assertSame(2, $this->countRows('workspaces'));
    }

    public function testUserWithoutRecordsCanBeDeleted(): void
    {
        $this->db->execute(
            'INSERT INTO `users` (`id`, `email`, `password_hash`, `name`, `role`, `is_active`) VALUES (?, ?, ?, ?, ?, 1)',
            ['user-unused', 'unused@vendre.test', '', 'Unused', 'sales']
        );
        (new UserRepository($this->db))->deleteUser('user-unused');
        self::assertSame(1, $this->countRows('users'));
    }
}
