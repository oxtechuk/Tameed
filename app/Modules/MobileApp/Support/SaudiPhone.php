<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Support;

/**
 * Saudi mobile numbers in the local form used across the CRM (05xxxxxxxx).
 */
final class SaudiPhone
{
    /**
     * 05xxxxxxxx, 5xxxxxxxx, 9665xxxxxxxx, +966 5x xxx xxxx, 009665... → 05xxxxxxxx (null when not a Saudi mobile).
     */
    public static function normalize(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', strtr((string) $phone, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']));

        $digits = match (true) {
            str_starts_with($digits, '00966') => substr($digits, 5),
            str_starts_with($digits, '966') => substr($digits, 3),
            str_starts_with($digits, '0') => substr($digits, 1),
            default => $digits,
        };

        return preg_match('/^5\d{8}$/', $digits) ? '0'.$digits : null;
    }

    /**
     * 05xxxxxxxx → 9665xxxxxxxx (SMS / WhatsApp gateways, and the form the CRM stores on leads and bookings).
     */
    public static function international(string $phone): string
    {
        return '966'.substr($phone, 1);
    }
}
