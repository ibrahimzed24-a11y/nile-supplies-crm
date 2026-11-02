<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\WordPress;

use Vendre\Crm\Infrastructure\Auth\Session;
use Vendre\Crm\Infrastructure\Security\Csrf;

/**
 * CSRF through WordPress nonces (wp_create_nonce / wp_verify_nonce).
 */
class WpCsrf extends Csrf
{
    public const ACTION = 'vendre_crm';
    public const FIELD = '_vendre_nonce';

    public function __construct(Session $session)
    {
        parent::__construct($session, self::FIELD);
    }

    public function generate(): string
    {
        return wp_create_nonce(self::ACTION);
    }

    public function verify(string $token): bool
    {
        return $token !== '' && wp_verify_nonce($token, self::ACTION) !== false;
    }
}
