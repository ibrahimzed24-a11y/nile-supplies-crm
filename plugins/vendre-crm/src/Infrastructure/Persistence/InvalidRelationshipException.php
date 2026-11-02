<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence;

/**
 * Thrown by a repository when two linked records in the same workspace do not
 * fit together, for example a lead whose contact belongs to a different
 * organization than the lead. Extends InvalidArgumentException so callers
 * treat it as invalid input; the message carries no ids.
 */
class InvalidRelationshipException extends \InvalidArgumentException
{
    public function __construct(string $message = 'The linked records do not belong together.')
    {
        parent::__construct($message);
    }
}
