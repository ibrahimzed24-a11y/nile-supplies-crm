<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

/** The acting user is a member of the workspace but their role does not allow the action. */
final class ActionNotAllowedException extends \DomainException
{
}
