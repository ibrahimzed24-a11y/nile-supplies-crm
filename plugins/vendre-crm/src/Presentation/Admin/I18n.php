<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

/**
 * Translation wrapper for admin screens. Uses WordPress __() when it is loaded
 * (text domain vendre-crm) and returns the source string in unit tests.
 */
final class I18n
{
    public const DOMAIN = 'vendre-crm';

    public static function t(string $text): string
    {
        return function_exists('__') ? (string) __($text, self::DOMAIN) : $text;
    }
}
