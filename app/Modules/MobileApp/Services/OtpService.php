<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Services;

use App\Modules\MobileApp\Contracts\OtpSender;
use Illuminate\Support\Facades\Cache;

/**
 * One-time login codes for the app. Stored hashed in the cache (no session on mobile),
 * valid 5 minutes, 5 wrong tries at most, one new code per minute per phone.
 */
class OtpService
{
    public const TTL_SECONDS = 300;

    public const RESEND_SECONDS = 60;

    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly OtpSender $sender,
        private readonly MobileSettings $settings,
    ) {}

    /**
     * @return array{sent: bool, reason?: string, retry_after?: int, expires_in?: int}
     */
    public function send(string $phone, string $locale = 'ar'): array
    {
        if ($this->isReviewPhone($phone)) {
            return ['sent' => true, 'expires_in' => self::TTL_SECONDS];
        }

        $cooldownKey = $this->key($phone, 'cooldown');
        if (Cache::has($cooldownKey)) {
            return ['sent' => false, 'reason' => 'cooldown', 'retry_after' => self::RESEND_SECONDS];
        }

        $length = max(4, min(6, (int) $this->settings->get('auth.otp_length', 4)));
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);

        $message = $locale === 'en'
            ? "Your verification code is {$code}. Valid for 5 minutes."
            : "رمز التحقق الخاص بك: {$code}\nصالح لمدة 5 دقائق.";

        $channel = (string) $this->settings->get('auth.otp_channel', 'sms');

        if (! $this->sender->send($phone, $message, in_array($channel, MobileSettings::OTP_CHANNELS, true) ? $channel : 'sms')) {
            return ['sent' => false, 'reason' => 'gateway'];
        }

        Cache::put($this->key($phone, 'code'), ['hash' => hash('sha256', $code), 'attempts' => 0], self::TTL_SECONDS);
        Cache::put($cooldownKey, true, self::RESEND_SECONDS);

        return ['sent' => true, 'expires_in' => self::TTL_SECONDS];
    }

    /**
     * @return array{valid: bool, reason?: string}
     */
    public function verify(string $phone, string $code): array
    {
        if ($this->isReviewPhone($phone)) {
            $expected = (string) $this->settings->get('auth.review_code', '');

            return $expected !== '' && hash_equals($expected, trim($code)) ? ['valid' => true] : ['valid' => false, 'reason' => 'invalid'];
        }

        $key = $this->key($phone, 'code');
        $data = Cache::get($key);

        if (! is_array($data)) {
            return ['valid' => false, 'reason' => 'expired'];
        }

        if ($data['attempts'] >= self::MAX_ATTEMPTS) {
            Cache::forget($key);

            return ['valid' => false, 'reason' => 'too_many_attempts'];
        }

        if (! hash_equals($data['hash'], hash('sha256', trim($code)))) {
            $data['attempts']++;
            Cache::put($key, $data, self::TTL_SECONDS);

            return ['valid' => false, 'reason' => 'invalid'];
        }

        Cache::forget($key);

        return ['valid' => true];
    }

    private function isReviewPhone(string $phone): bool
    {
        $reviewPhone = (string) $this->settings->get('auth.review_phone', '');

        return $reviewPhone !== '' && $reviewPhone === $phone && (string) $this->settings->get('auth.review_code', '') !== '';
    }

    private function key(string $phone, string $suffix): string
    {
        return "mobile-app.otp.{$suffix}.".hash('sha256', $phone);
    }
}
