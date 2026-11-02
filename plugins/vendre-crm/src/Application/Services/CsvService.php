<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Domain\RepositoryInterfaces\OrganizationRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\ContactRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\LeadRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DealRepositoryInterface;

/**
 * CSV import/export with column mapping, preview, validation, duplicate warnings,
 * workspace selection, permission validation, and CSV formula injection protection.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
class CsvService
{
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\x1b"];

    public function __construct(
        private OrganizationRepositoryInterface $orgRepo,
        private ContactRepositoryInterface $contactRepo,
        private LeadRepositoryInterface $leadRepo,
        private DealRepositoryInterface $dealRepo,
    ) {}

    /**
     * Sanitize a cell value to prevent CSV formula injection.
     * Values starting with dangerous prefixes are prefixed with a tab or apostrophe.
     */
    public static function sanitizeCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $text = (string) $value;
        foreach (self::FORMULA_PREFIXES as $prefix) {
            if (str_starts_with($text, $prefix)) {
                return "\t" . $text;
            }
        }
        return $text;
    }

    /**
     * Escape a cell for CSV output (RFC 4180).
     */
    public static function escapeCell(string $value): string
    {
        $needsQuotes = (str_contains($value, ',') || str_contains($value, '"') || str_contains($value, "\n") || str_contains($value, "\r"));
        if ($needsQuotes) {
            return '"' . str_replace('"', '""', $value) . '"';
        }
        return $value;
    }

    /**
     * Export a list of rows to CSV string with headers.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $columns
     */
    public function export(array $columns, array $rows): string
    {
        $out = [];
        $out[] = implode(',', array_map([self::class, 'escapeCell'], $columns));
        foreach ($rows as $row) {
            $cells = [];
            foreach ($columns as $col) {
                $cells[] = self::escapeCell(self::sanitizeCell($row[$col] ?? ''));
            }
            $out[] = implode(',', $cells);
        }
        return implode("\n", $out) . "\n";
    }

    /**
     * Parse an uploaded CSV file into header + rows.
     *
     * @param string $filePath
     * @return array{headers: list<string>, rows: list<array<string, mixed>>}
     */
    public function parse(string $filePath): array
    {
        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            throw new \InvalidArgumentException('Cannot open CSV file.');
        }

        $headers = fgetcsv($handle);
        if ($headers === false) {
            fclose($handle);
            throw new \InvalidArgumentException('CSV file is empty or has no header row.');
        }
        $headers = array_map(fn($h) => $h === null ? '' : trim((string) $h), $headers);

        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            if (count($row) === 1 && $row[0] === '') {
                continue; // skip blank lines
            }
            $record = [];
            foreach ($headers as $i => $header) {
                $record[$header] = $row[$i] ?? null;
            }
            $rows[] = $record;
        }
        fclose($handle);

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Validate import rows for a given entity type. Returns validation result with
     * errors per row and duplicate warnings.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $columnMap target_column -> source_column
     * @param string $workspaceId
     * @return array{valid: bool, rows: list<array<string, mixed>>, errors: list<array<string, mixed>>, duplicates: list<array<string, mixed>>}
     */
    public function validateImport(string $entityType, array $rows, array $columnMap, string $workspaceId): array
    {
        $errors = [];
        $duplicates = [];
        $cleanRows = [];

        $allowedEntities = ['organization', 'contact', 'lead', 'deal'];
        if (!in_array($entityType, $allowedEntities, true)) {
            throw new \InvalidArgumentException('Invalid entity type for import.');
        }

        foreach ($rows as $index => $row) {
            $rowNum = $index + 2; // header is row 1
            $mapped = [];
            foreach ($columnMap as $target => $source) {
                $mapped[$target] = $row[$source] ?? null;
            }

            $rowErrors = [];

            // Required field checks
            if ($entityType === 'organization') {
                if (trim($mapped['name'] ?? '') === '') {
                    $rowErrors[] = 'Organization name is required.';
                }
                if (isset($mapped['business_email']) && $mapped['business_email'] !== null && filter_var($mapped['business_email'], FILTER_VALIDATE_EMAIL) === false) {
                    $rowErrors[] = 'Invalid business email.';
                }
                if (isset($mapped['website']) && $mapped['website'] !== null && filter_var($mapped['website'], FILTER_VALIDATE_URL) === false) {
                    $rowErrors[] = 'Invalid website URL.';
                }
                // duplicate warning by email
                if (isset($mapped['business_email']) && $mapped['business_email'] !== null && trim($mapped['business_email']) !== '') {
                    $existing = $this->orgRepo->findByEmail($workspaceId, $mapped['business_email']);
                    if ($existing !== null) {
                        $duplicates[] = ['row' => $rowNum, 'entity' => 'organization', 'field' => 'business_email', 'value' => $mapped['business_email'], 'matched_id' => $existing->id];
                    }
                }
            } elseif ($entityType === 'contact') {
                if (trim($mapped['first_name'] ?? '') === '' || trim($mapped['last_name'] ?? '') === '') {
                    $rowErrors[] = 'First and last name are required.';
                }
                if (isset($mapped['email']) && $mapped['email'] !== null && filter_var($mapped['email'], FILTER_VALIDATE_EMAIL) === false) {
                    $rowErrors[] = 'Invalid email.';
                }
                if (isset($mapped['email']) && $mapped['email'] !== null && trim($mapped['email']) !== '') {
                    $existing = $this->contactRepo->findByEmail($workspaceId, $mapped['email']);
                    if ($existing !== null) {
                        $duplicates[] = ['row' => $rowNum, 'entity' => 'contact', 'field' => 'email', 'value' => $mapped['email'], 'matched_id' => $existing->id];
                    }
                }
            } elseif ($entityType === 'lead') {
                if (trim($mapped['name'] ?? '') === '') {
                    $rowErrors[] = 'Lead name is required.';
                }
            } elseif ($entityType === 'deal') {
                if (trim($mapped['name'] ?? '') === '') {
                    $rowErrors[] = 'Deal name is required.';
                }
            }

            if ($rowErrors !== []) {
                $errors[] = ['row' => $rowNum, 'errors' => $rowErrors, 'data' => $mapped];
            } else {
                $cleanRows[] = $mapped;
            }
        }

        return [
            'valid' => $errors === [],
            'rows' => $cleanRows,
            'errors' => $errors,
            'duplicates' => $duplicates,
        ];
    }

    /**
     * Import validated rows via the appropriate service. Caller must pass a callable
     * that performs the actual creation (to keep this service decoupled).
     *
     * @param list<array<string, mixed>> $rows
     * @param callable $creator (array $row, string $userId): mixed
     * @return array{imported: int, failed: int, errors: list<array<string, mixed>>}
     */
    public function importRows(array $rows, callable $creator, string $userId): array
    {
        $imported = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $row) {
            $rowNum = $index + 2;
            try {
                $creator($row, $userId);
                $imported++;
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'error' => $e->getMessage()];
            }
        }

        return ['imported' => $imported, 'failed' => $failed, 'errors' => $errors];
    }
}
