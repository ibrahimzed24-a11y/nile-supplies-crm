<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Security;

/**
 * CSRF protection using double-submit cookie / session tokens.
 *
 * Katteb: WordPress port can use wp_nonce_field / check_admin_referer,
 * keeping the verify() contract.
 */
class Csrf
{
    public function __construct(private \Vendre\Crm\Infrastructure\Auth\Session $session, private string $tokenName = 'vendre_csrf_token')
    {
    }

    public function generate(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->session->set($this->tokenName, $token);
        return $token;
    }

    public function verify(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        $stored = $this->session->get($this->tokenName, '');
        if ($stored === '') {
            return false;
        }
        return $this->hashEquals($stored, $token);
    }

    /**
     * Constant-time comparison.
     */
    private function hashEquals(string $a, string $b): bool
    {
        if (strlen($a) !== strlen($b)) {
            return false;
        }
        $result = 0;
        for ($i = 0; $i < strlen($a); $i++) {
            $result |= ord($a[$i]) ^ ord($b[$i]);
        }
        return $result === 0;
    }

    public function tokenName(): string
    {
        return $this->tokenName;
    }
}
