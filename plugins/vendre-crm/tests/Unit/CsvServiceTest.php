<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendre\Crm\Application\Services\CsvService;
use Vendre\Crm\Domain\RepositoryInterfaces\ContactRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DealRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\LeadRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\OrganizationRepositoryInterface;

class CsvServiceTest extends TestCase
{
    public function testSanitizeCellBlocksFormulaInjection(): void
    {
        $dangerous = ['=1+1', '+1+1', '-1+1', '@1+1', chr(0x1B) . 'cmd', "\t" . 'evil'];
        foreach ($dangerous as $value) {
            $result = CsvService::sanitizeCell($value);
            $this->assertStringStartsWith("\t", $result, 'Formula injection not blocked for: ' . var_export($value, true));
        }
    }

    public function testSanitizeCellLeavesNormalValuesUnchanged(): void
    {
        $this->assertSame('hello', CsvService::sanitizeCell('hello'));
        $this->assertSame('123', CsvService::sanitizeCell('123'));
        $this->assertSame('', CsvService::sanitizeCell(null));
    }

    public function testEscapeCellQuotesCommasAndNewlines(): void
    {
        $this->assertSame('"he said ""hi"""', CsvService::escapeCell('he said "hi"'));
        $this->assertSame('"a,b"', CsvService::escapeCell('a,b'));
        $this->assertSame("\"a\nb\"", CsvService::escapeCell("a\nb"));
    }

    public function testExportProducesHeaderAndRows(): void
    {
        $csvService = new CsvService(
            $this->createMock(OrganizationRepositoryInterface::class),
            $this->createMock(ContactRepositoryInterface::class),
            $this->createMock(LeadRepositoryInterface::class),
            $this->createMock(DealRepositoryInterface::class)
        );
        $csv = $csvService->export(
            ['id', 'name'],
            [['id' => 1, 'name' => '=cmd|\'/C calc!\'', 'extra' => 'x']]
        );
        $lines = explode("\n", trim($csv));
        $this->assertSame('id,name', $lines[0]);
        // Formula injection cell (2nd field) should be tab-prefixed
        $this->assertStringContainsString("\t=cmd", $lines[1]);
    }
}
