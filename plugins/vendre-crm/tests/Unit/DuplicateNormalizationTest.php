<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendre\Crm\Application\Services\DuplicateDetectionService;
use Vendre\Crm\Domain\RepositoryInterfaces\ContactRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DuplicateMatchRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\OrganizationRepositoryInterface;

class DuplicateNormalizationTest extends TestCase
{
    private function service(): DuplicateDetectionService
    {
        return new DuplicateDetectionService(
            $this->createMock(OrganizationRepositoryInterface::class),
            $this->createMock(ContactRepositoryInterface::class),
            $this->createMock(DuplicateMatchRepositoryInterface::class)
        );
    }

    public function testNormalizeEmailLowercasesAndTrims(): void
    {
        $svc = $this->service();
        $ref = new \ReflectionMethod($svc, 'normalizeEmail');
        $ref->setAccessible(true);
        $this->assertSame('user@example.com', $ref->invoke($svc, '  User@Example.COM '));
    }

    public function testNormalizePhoneStripsNonDigits(): void
    {
        $svc = $this->service();
        $ref = new \ReflectionMethod($svc, 'normalizePhone');
        $ref->setAccessible(true);
        $this->assertSame('+201234567890', $ref->invoke($svc, '+20 123-456 7890'));
    }

    public function testExtractDomainStripsWwwAndProtocol(): void
    {
        $svc = $this->service();
        $ref = new \ReflectionMethod($svc, 'extractDomain');
        $ref->setAccessible(true);
        $this->assertSame('example.com', $ref->invoke($svc, 'https://www.example.com/path'));
    }
}
