<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence;

/**
 * Thrown by the repositories when a write would touch or link a record that
 * belongs to another workspace. Extends DomainException so the existing
 * controllers show it as an ordinary "not found" error; the message carries
 * no ids.
 */
class CrossWorkspaceAccessException extends \DomainException
{
    public function __construct(string $message = 'Record not found in this workspace.')
    {
        parent::__construct($message);
    }
}
