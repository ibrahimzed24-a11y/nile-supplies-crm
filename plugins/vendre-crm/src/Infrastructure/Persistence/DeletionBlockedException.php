<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence;

/**
 * A workspace or user still has records, so it is not deleted (Option C, RESTRICT).
 */
final class DeletionBlockedException extends \DomainException
{
    /**
     * @param array<string, int> $counts table => rows that still reference it
     */
    public function __construct(string $message, public readonly array $counts)
    {
        parent::__construct($message);
    }
}
