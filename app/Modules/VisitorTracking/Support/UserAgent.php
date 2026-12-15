<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Support;

/**
 * Lightweight user-agent classification (device / browser / OS / bot). Good enough for
 * dashboards; no dependency and no fingerprinting.
 */
final class UserAgent
{
    private const BOT_PATTERN = '/bot|crawl|spider|slurp|facebookexternalhit|whatsapp|telegram|preview|headless|lighthouse|pingdom|uptime|monitor|curl|wget|python-requests|axios\/|go-http-client|httpclient/i';

    public function __construct(private readonly string $userAgent) {}

    public function isBot(): bool
    {
        return $this->userAgent === '' || (bool) preg_match(self::BOT_PATTERN, $this->userAgent);
    }

    public function device(): string
    {
        return match (true) {
            (bool) preg_match('/ipad|tablet|kindle|silk|(android(?!.*mobile))/i', $this->userAgent) => 'tablet',
            (bool) preg_match('/mobile|iphone|ipod|android|blackberry|opera mini|iemobile/i', $this->userAgent) => 'mobile',
            default => 'desktop',
        };
    }

    public function browser(): string
    {
        return match (true) {
            str_contains($this->userAgent, 'SamsungBrowser') => 'Samsung Internet',
            (bool) preg_match('/Edg(e|A|iOS)?\//', $this->userAgent) => 'Edge',
            (bool) preg_match('/OPR\/|Opera/', $this->userAgent) => 'Opera',
            (bool) preg_match('/Snapchat/i', $this->userAgent) => 'Snapchat',
            (bool) preg_match('/Instagram/i', $this->userAgent) => 'Instagram',
            (bool) preg_match('/FBAN|FBAV/', $this->userAgent) => 'Facebook',
            (bool) preg_match('/TikTok|musical_ly|BytedanceWebview/i', $this->userAgent) => 'TikTok',
            (bool) preg_match('/CriOS|Chrome\//', $this->userAgent) => 'Chrome',
            (bool) preg_match('/FxiOS|Firefox\//', $this->userAgent) => 'Firefox',
            (bool) preg_match('/Safari\//', $this->userAgent) => 'Safari',
            default => 'Other',
        };
    }

    public function os(): string
    {
        return match (true) {
            (bool) preg_match('/iPhone|iPad|iPod/', $this->userAgent) => 'iOS',
            str_contains($this->userAgent, 'Android') => 'Android',
            str_contains($this->userAgent, 'Windows') => 'Windows',
            (bool) preg_match('/Mac OS X|Macintosh/', $this->userAgent) => 'macOS',
            str_contains($this->userAgent, 'CrOS') => 'ChromeOS',
            str_contains($this->userAgent, 'Linux') => 'Linux',
            default => 'Other',
        };
    }
}
