<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;

final class AdminGuardTest extends TestCase
{
    /** @var list<string> */
    private array $nonceActions = [];

    private function user(): User
    {
        return new User('7', 'sales@test.test', '', 'Sales', 'sales', true, new \DateTimeImmutable());
    }

    /** @param array<string, string> $roles */
    private function guard(array $roles, bool $activeA = true): AdminGuard
    {
        $perms = new FakePermissionRepository([
            FakePermissionRepository::workspace('ws-a', 'VENDRE Sales', $activeA),
            FakePermissionRepository::workspace('ws-b', 'Agency Sales'),
        ], $roles);
        return new AdminGuard($perms, function (string $nonce, string $action): bool {
            $this->nonceActions[] = $action;
            return $nonce === 'good';
        });
    }

    public function testNoActiveWorkspaceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->guard(['ws-a' => 'admin'])->workspace($this->user(), null, 'view', 'organization');
    }

    public function testWorkspaceTheUserIsNotAMemberOfIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->guard(['ws-a' => 'admin'])->workspace($this->user(), 'ws-b', 'view', 'organization');
    }

    public function testUnknownWorkspaceIdIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->guard(['ws-a' => 'admin'])->workspace($this->user(), "ws-a' OR '1'='1", 'view', 'organization');
    }

    public function testInactiveWorkspaceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->guard(['ws-a' => 'admin'], false)->workspace($this->user(), 'ws-a', 'view', 'organization');
    }

    public function testRoleWithoutTheActionIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->guard(['ws-a' => 'view_only'])->workspace($this->user(), 'ws-a', 'create', 'organization');
    }

    public function testSalesCannotDelete(): void
    {
        $guard = $this->guard(['ws-a' => 'sales']);
        $ws = $guard->workspace($this->user(), 'ws-a', 'view', 'organization');
        $this->assertTrue($guard->allows($this->user(), $ws, 'create', 'organization'));
        $this->assertFalse($guard->allows($this->user(), $ws, 'delete', 'organization'));
    }

    public function testMemberWithTheActionGetsTheWorkspace(): void
    {
        $ws = $this->guard(['ws-a' => 'manager'])->workspace($this->user(), 'ws-a', 'delete', 'organization');
        $this->assertSame('ws-a', $ws->id);
    }

    public function testMissingNonceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->guard(['ws-a' => 'admin'])->verifyNonce([], 'vendre_org_create');
    }

    public function testNonArrayNonceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->guard(['ws-a' => 'admin'])->verifyNonce([AdminGuard::NONCE_FIELD => ['good']], 'vendre_org_create');
    }

    public function testWrongNonceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->guard(['ws-a' => 'admin'])->verifyNonce([AdminGuard::NONCE_FIELD => 'forged'], 'vendre_org_create');
    }

    public function testNonceIsCheckedAgainstTheFormAction(): void
    {
        $this->guard(['ws-a' => 'admin'])->verifyNonce([AdminGuard::NONCE_FIELD => 'good'], 'vendre_org_delete');
        $this->assertSame(['vendre_org_delete'], $this->nonceActions);
    }
}
