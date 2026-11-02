<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

/** Raised when an admin request lacks a valid nonce, membership or permission. Maps to HTTP 403. */
final class AccessDeniedException extends \DomainException
{
}
