<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Contracts;

/**
 * Delivers a login code to a phone (05xxxxxxxx). Swappable in tests or for another SMS provider.
 */
interface OtpSender
{
    public function send(string $phone, string $message, string $channel): bool;
}
