<?php

declare(strict_types=1);

namespace Vendre\Crm\Presentation\Admin;

/** Output escaping for admin screens; same result as esc_html/esc_attr for text and attributes. */
final class Html
{
    public static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Only http(s) links are ever rendered as href. */
    public static function isWebUrl(?string $value): bool
    {
        return $value !== null && preg_match('#^https?://[^\s<>"]+$#i', $value) === 1;
    }
}
