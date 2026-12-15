<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Services;

use App\Modules\VisitorTracking\Models\TrackingEvent;
use App\Modules\VisitorTracking\Models\TrackingSession;
use App\Modules\VisitorTracking\Models\TrackingVisitor;
use App\Modules\VisitorTracking\Support\UserAgent;
use App\Services\AttributionHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores a batch of storefront events (sent by visitor-tracking.js) for one visitor / session.
 */
class EventCollector
{
    /** Activity-only events: they keep the session alive but are not stored. */
    private const ACTIVITY_TYPES = ['heartbeat'];

    public function __construct(private readonly TrackingSettings $settings) {}

    /**
     * Whether the visitor allowed analytics, given the site's consent mode.
     *
     * @param  array<string, mixed>|null  $consent
     */
    public function analyticsAllowed(?array $consent): bool
    {
        return match ($this->settings->mode()) {
            'none' => true,
            'opt_out' => ($consent['analytics'] ?? true) !== false,
            default => (bool) ($consent['analytics'] ?? false),
        };
    }

    /**
     * @param  array<string, mixed>  $payload  validated: visitor_id, session_id, consent, context, events, sent_at
     * @return int number of events stored
     */
    public function collect(Request $request, array $payload): int
    {
        $userAgent = new UserAgent((string) $request->userAgent());

        if (! $this->settings->isEnabled() || $userAgent->isBot() || ! $this->analyticsAllowed($payload['consent'] ?? null)) {
            return 0;
        }

        $now = now();
        $clockSkew = isset($payload['sent_at']) ? (int) $payload['sent_at'] - $now->getTimestampMs() : 0;
        $context = (array) ($payload['context'] ?? []);

        return DB::transaction(function () use ($request, $payload, $userAgent, $now, $clockSkew, $context): int {
            $visitor = TrackingVisitor::query()->firstOrCreate(['uuid' => $payload['visitor_id']], [
                'first_seen_at' => $now,
                'device' => $userAgent->device(),
                'browser' => $userAgent->browser(),
                'os' => $userAgent->os(),
                'country' => $this->country($request),
                'language' => Str::limit((string) ($context['language'] ?? ''), 10, ''),
                'consent_analytics' => true,
                'consent_marketing' => (bool) ($payload['consent']['marketing'] ?? false),
            ]);

            $session = $this->session($request, $visitor, (string) $payload['session_id'], $context, $userAgent, $now);

            $rows = [];
            $pageViews = 0;
            $exitPage = null;

            foreach ((array) $payload['events'] as $event) {
                $type = (string) $event['type'];
                if (in_array($type, self::ACTIVITY_TYPES, true) || in_array($type, TrackingEvent::SERVER_TYPES, true)) {
                    continue;
                }

                $path = $this->path($event['path'] ?? null);
                if ($type === 'page_view') {
                    $pageViews++;
                    $exitPage = $path;
                }

                $rows[] = [
                    'visitor_id' => $visitor->id,
                    'session_id' => $session->id,
                    'type' => $type,
                    'name' => isset($event['name']) ? Str::limit((string) $event['name'], 150, '') : null,
                    'path' => $path,
                    'title' => isset($event['title']) ? Str::limit((string) $event['title'], 255, '') : null,
                    'properties' => empty($event['properties']) ? null : json_encode($this->properties((array) $event['properties']), JSON_UNESCAPED_UNICODE),
                    'created_at' => $this->eventTime($event['ts'] ?? null, $clockSkew, $now),
                ];
            }

            if ($rows !== []) {
                TrackingEvent::query()->insert($rows);
            }

            $session->forceFill([
                'pageviews' => $session->pageviews + $pageViews,
                'events_count' => $session->events_count + count($rows),
                'landing_page' => $session->landing_page ?? $exitPage,
                'exit_page' => $exitPage ?? $session->exit_page,
                'last_activity_at' => $now,
                'duration_seconds' => max(0, (int) $session->started_at->diffInSeconds($now, true)),
            ])->save();

            $visitor->forceFill([
                'pageviews_count' => $visitor->pageviews_count + $pageViews,
                'events_count' => $visitor->events_count + count($rows),
                'landing_page' => $visitor->landing_page ?? $session->landing_page,
                'last_seen_at' => $now,
            ])->save();

            return count($rows);
        });
    }

    /**
     * The visit this batch belongs to; a new one (with its traffic source) when the id is unknown.
     *
     * @param  array<string, mixed>  $context
     */
    private function session(Request $request, TrackingVisitor $visitor, string $uuid, array $context, UserAgent $userAgent, Carbon $now): TrackingSession
    {
        $session = TrackingSession::query()->where('uuid', $uuid)->first();

        if ($session && $session->visitor_id === $visitor->id) {
            return $session;
        }

        $referrer = $this->externalReferrer($request, $context['referrer'] ?? null);
        $channel = AttributionHelper::resolveChannel(
            $context['utm_source'] ?? null,
            $context['utm_medium'] ?? null,
            $referrer,
            $context['click_id'] ?? null,
        );

        $session = TrackingSession::query()->create([
            // A session id already used by another browser is never shared.
            'uuid' => $session ? (string) Str::uuid() : $uuid,
            'visitor_id' => $visitor->id,
            'channel' => Str::limit($channel, 100, ''),
            'utm_source' => $this->short($context['utm_source'] ?? null),
            'utm_medium' => $this->short($context['utm_medium'] ?? null),
            'utm_campaign' => $this->short($context['utm_campaign'] ?? null),
            'referrer' => $referrer,
            'landing_page' => $this->path($context['landing'] ?? null),
            'device' => $userAgent->device(),
            'started_at' => $now,
            'last_activity_at' => $now,
        ]);

        $visitor->forceFill([
            'sessions_count' => $visitor->sessions_count + 1,
            'last_channel' => $session->channel,
            'first_channel' => $visitor->first_channel ?? $session->channel,
            'first_utm_source' => $visitor->first_channel ? $visitor->first_utm_source : $session->utm_source,
            'first_utm_medium' => $visitor->first_channel ? $visitor->first_utm_medium : $session->utm_medium,
            'first_utm_campaign' => $visitor->first_channel ? $visitor->first_utm_campaign : $session->utm_campaign,
            'first_referrer' => $visitor->first_channel ? $visitor->first_referrer : $referrer,
        ])->save();

        return $session;
    }

    private function externalReferrer(Request $request, mixed $referrer): ?string
    {
        if (! is_string($referrer) || $referrer === '') {
            return null;
        }

        $host = parse_url($referrer, PHP_URL_HOST);

        return is_string($host) && strcasecmp($host, $request->getHost()) !== 0 ? Str::limit($referrer, 500, '') : null;
    }

    private function country(Request $request): ?string
    {
        $country = strtoupper((string) $request->header('CF-IPCountry', ''));

        return preg_match('/^[A-Z]{2}$/', $country) && $country !== 'XX' ? $country : null;
    }

    private function path(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        return Str::limit(parse_url($path, PHP_URL_PATH) ?: $path, 500, '');
    }

    private function short(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? Str::limit($value, 150, '') : null;
    }

    /**
     * Scalars only, short keys and values: properties are for reporting, not for storing payloads.
     *
     * @param  array<mixed>  $properties
     * @return array<string, scalar|null>
     */
    private function properties(array $properties): array
    {
        $clean = [];

        foreach (array_slice($properties, 0, 15, true) as $key => $value) {
            if (! is_string($key) || ! (is_scalar($value) || $value === null)) {
                continue;
            }

            $clean[Str::limit($key, 40, '')] = is_string($value) ? Str::limit($value, 255, '') : $value;
        }

        return $clean;
    }

    /**
     * Client timestamps are corrected for clock skew and kept within the last hour.
     */
    private function eventTime(mixed $timestamp, int $clockSkew, Carbon $now): string
    {
        if (! is_numeric($timestamp)) {
            return $now->toDateTimeString();
        }

        $milliseconds = (int) $timestamp - $clockSkew;
        $min = $now->copy()->subHour()->getTimestampMs();

        return Carbon::createFromTimestampMs(min(max($milliseconds, $min), $now->getTimestampMs()))
            ->setTimezone($now->getTimezone())
            ->toDateTimeString();
    }
}
