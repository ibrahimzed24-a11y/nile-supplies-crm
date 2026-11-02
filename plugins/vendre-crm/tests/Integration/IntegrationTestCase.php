<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Vendre\Crm\Container;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\Persistence\Repositories\OrganizationRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ContactRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\LeadRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\DealRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\TaskRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Application\Services\OrganizationService;
use Vendre\Crm\Application\Services\ContactService;
use Vendre\Crm\Application\Services\LeadService;
use Vendre\Crm\Application\Services\DealService;
use Vendre\Crm\Application\Services\TaskService;
use Vendre\Crm\Application\Services\DashboardService;
use Vendre\Crm\Application\Services\AuthService;
use Vendre\Crm\Infrastructure\Auth\Session;
use Vendre\Crm\Infrastructure\Security\Csrf;
use Vendre\Crm\Domain\RepositoryInterfaces\AuthRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\PermissionRepositoryInterface;

/**
 * Base integration test case using an isolated in-memory SQLite database.
 * Each test gets a fresh database. No production data is used.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected Database $db;
    protected Container $container;
    protected string $workspaceId = 'ws-vendre-sales';
    protected string $workspaceIdB = 'ws-agency-sales';
    protected string $userId = 'user-admin';

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new Database(['dsn' => 'sqlite::memory:']);
        $this->db->getPdo()->exec('PRAGMA foreign_keys = ON;');

        $this->createSchema();
        $this->seedWorkspaceAndUser();

        $this->container = new Container();
        $this->container->instance('db', $this->db);
        $this->container->instance('session', new Session([]));
        $this->container->instance('csrf', new Csrf(new Session([])));
        $this->container->instance('auth_repo', $this->createMock(AuthRepositoryInterface::class));
        $this->container->instance('permission_repo', $this->createMock(PermissionRepositoryInterface::class));
    }

    private function createSchema(): void
    {
        $sql = file_get_contents(__DIR__ . '/schema.sqlite.sql');
        $this->executeMulti($sql);
    }

    private function executeMulti(string $sql): void
    {
        foreach (array_map('trim', preg_split('/;\s*[\r\n]+/', $sql)) as $stmt) {
            $stmt = preg_replace('/--.*/', '', $stmt);
            if ($stmt === '') {
                continue;
            }
            // Strip MySQL-specific table options not supported by SQLite.
            $stmt = preg_replace(
                '/\s*(ENGINE\s*=\s*\S+|DEFAULT\s+CHARSET\s*=\s*\S+|COLLATE\s+\S+|AUTO_INCREMENT)\b/i',
                '',
                $stmt
            );
            try {
                $this->db->execute($stmt);
            } catch (\Throwable $e) {
                // SQLite compatibility: ignore unsupported options.
            }
        }
    }

    private function seedWorkspaceAndUser(): void
    {
        $this->db->execute(
            'INSERT INTO `workspaces` (`id`, `name`, `slug`, `code`, `is_active`) VALUES (?, ?, ?, ?, 1), (?, ?, ?, ?, 1)',
            [$this->workspaceId, 'VENDRE Sales', 'vendre-sales', 'VS',
             $this->workspaceIdB, 'Agency Sales', 'agency-sales', 'AS']
        );
        $this->db->execute(
            'INSERT INTO `users` (`id`, `email`, `password_hash`, `name`, `role`, `is_active`) VALUES (?, ?, ?, ?, ?, 1)',
            [$this->userId, 'admin@vendre.test', password_hash('secret', PASSWORD_DEFAULT), 'Admin', 'admin']
        );
        $this->db->execute(
            'INSERT INTO `workspace_members` (`id`, `workspace_id`, `user_id`, `role`) VALUES (?, ?, ?, ?), (?, ?, ?, ?)',
            ['wm1', $this->workspaceId, $this->userId, 'admin', 'wm2', $this->workspaceIdB, $this->userId, 'admin']
        );
    }

    protected function orgService(): OrganizationService
    {
        return new OrganizationService(
            new OrganizationRepository($this->db),
            new AuditLogRepository($this->db),
            new Session([])
        );
    }

    protected function contactService(): ContactService
    {
        return new ContactService(
            new ContactRepository($this->db),
            new AuditLogRepository($this->db)
        );
    }

    protected function leadService(): LeadService
    {
        return new LeadService(
            new LeadRepository($this->db),
            new DealRepository($this->db),
            new AuditLogRepository($this->db)
        );
    }

    protected function dealService(): DealService
    {
        return new DealService(
            new DealRepository($this->db),
            new AuditLogRepository($this->db)
        );
    }

    protected function taskService(): TaskService
    {
        return new TaskService(
            new TaskRepository($this->db),
            new AuditLogRepository($this->db)
        );
    }

    protected function dashboardService(): DashboardService
    {
        return new DashboardService(
            new OrganizationRepository($this->db),
            new LeadRepository($this->db),
            new DealRepository($this->db),
            new TaskRepository($this->db),
            $this->createMock(\Vendre\Crm\Domain\RepositoryInterfaces\ActivityRepositoryInterface::class)
        );
    }
}
