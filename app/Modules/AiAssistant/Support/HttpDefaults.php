<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Support;

/**
 * Guzzle options shared by the provider adapters.
 */
final class HttpDefaults
{
    /**
     * Local WAMP's PHP ships without a CA bundle in php.ini; use its bundled one when present.
     *
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        $caPath = 'C:/wamp64/bin/php/php8.4.15/extras/ssl/cacert.pem';

        return file_exists($caPath) ? ['verify' => $caPath] : [];
    }
}
