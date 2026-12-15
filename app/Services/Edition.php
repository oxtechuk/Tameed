<?php

declare(strict_types=1);

namespace App\Services;

/**
 * The client's Sitekit edition (config sitekit.edition, from SITEKIT_EDITION in .env).
 * Paid features check it on the server; the admin panel can only read it.
 */
final class Edition
{
    public const STANDARD = 'standard';

    public const ENTERPRISE = 'enterprise';

    public static function current(): string
    {
        $edition = strtolower(trim((string) config('sitekit.edition', self::STANDARD)));

        return $edition === self::ENTERPRISE ? self::ENTERPRISE : self::STANDARD;
    }

    public static function isEnterprise(): bool
    {
        return self::current() === self::ENTERPRISE;
    }
}
