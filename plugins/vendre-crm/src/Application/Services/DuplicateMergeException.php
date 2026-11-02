<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

/**
 * A merge that cannot happen. NOT_FOUND covers a missing record and a record of
 * another workspace alike, so the message never confirms a foreign id.
 */
final class DuplicateMergeException extends \DomainException
{
    public const NOT_FOUND = 'not_found';
    public const SAME_RECORD = 'same_record';
    public const INVALID_TYPE = 'invalid_type';

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
