<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Services;

use App\Modules\MobileApp\Models\MobileBanner;
use App\Modules\MobileApp\Models\MobileCustomer;
use App\Modules\MobileApp\Models\MobileDevice;
use App\Modules\MobileApp\Models\MobileEvent;
use App\Modules\MobileApp\Models\MobileSession;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores the analytics batches the app sends (POST /api/v1/mobile/analytics/events).
 */
class EventCollector
{
    public const SESSION_TIMEOUT_MINUTES = 30;

    /** Counted as a screen. */
    private const SCREEN_TYPES = ['screen_view', 'car_view'];

    /**
     * @param  array{session_id: string, events: list<array<string, mixed>>}  $batch
     * @return int stored events
     */
    public function collect(MobileDevice $device, ?MobileCustomer $customer, array $batch): int
    {
        $events = collect($batch['events'])
            ->filter(fn (array $event) => ! in_array($event['type'], MobileEvent::SERVER_TYPES, true))
            ->values();

        if ($events->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($device, $customer, $batch, $events): int {
            $session = $this->session($device, $customer, (string) $batch['session_id']);
            $now = now();
            $bannerViews = [];
            $bannerClicks = [];

            $rows = $events->map(function (array $event) use ($device, $customer, $session, $now, &$bannerViews, &$bannerClicks): array {
                $bannerId = isset($event['banner_id']) ? (int) $event['banner_id'] : null;
                if ($bannerId && $event['type'] === 'banner_view') {
                    $bannerViews[$bannerId] = ($bannerViews[$bannerId] ?? 0) + 1;
                }
                if ($bannerId && $event['type'] === 'banner_click') {
                    $bannerClicks[$bannerId] = ($bannerClicks[$bannerId] ?? 0) + 1;
                }

                return [
                    'device_id' => $device->id,
                    'session_id' => $session->id,
                    'customer_id' => $customer?->id,
                    'type' => $event['type'],
                    'name' => isset($event['name']) ? Str::limit((string) $event['name'], 150, '') : null,
                    'screen' => isset($event['screen']) ? Str::limit((string) $event['screen'], 100, '') : null,
                    'car_id' => isset($event['car_id']) ? (int) $event['car_id'] : null,
                    'banner_id' => $bannerId,
                    'properties' => isset($event['properties']) ? json_encode($this->flatProperties((array) $event['properties']), JSON_UNESCAPED_UNICODE) : null,
                    'created_at' => $this->eventTime($event, $now),
                ];
            });

            MobileEvent::query()->insert($rows->all());

            $screens = $events->whereIn('type', self::SCREEN_TYPES)->count();
            $lastAt = $rows->max('created_at');

            $session->forceFill([
                'customer_id' => $session->customer_id ?? $customer?->id,
                'screens' => $session->screens + $screens,
                'events_count' => $session->events_count + $rows->count(),
                'last_activity_at' => $lastAt,
                'duration_seconds' => max($session->duration_seconds, (int) $session->started_at->diffInSeconds($lastAt, true)),
            ])->save();

            foreach ($bannerViews as $id => $count) {
                MobileBanner::query()->whereKey($id)->increment('views_count', $count);
            }
            foreach ($bannerClicks as $id => $count) {
                MobileBanner::query()->whereKey($id)->increment('clicks_count', $count);
            }

            return $rows->count();
        });
    }

    /**
     * Write an event from the server (registered, login, booking_created) on the device's latest session.
     *
     * @param  array<string, scalar|null>  $properties
     */
    public function record(?MobileDevice $device, ?MobileCustomer $customer, string $type, ?string $name = null, array $properties = [], ?int $carId = null): void
    {
        $device ??= $customer?->devices()->latest('last_seen_at')->first();
        if (! $device) {
            return;
        }

        $session = $device->sessions()->latest('started_at')->first();

        MobileEvent::query()->create([
            'device_id' => $device->id,
            'session_id' => $session?->id,
            'customer_id' => $customer?->id,
            'type' => $type,
            'name' => $name !== null ? Str::limit($name, 150, '') : null,
            'car_id' => $carId,
            'properties' => $properties ?: null,
            'created_at' => now(),
        ]);
    }

    /**
     * The app's session id, or a new session when it is unknown, belongs to another device
     * or was idle for more than 30 minutes.
     */
    private function session(MobileDevice $device, ?MobileCustomer $customer, string $uuid): MobileSession
    {
        $session = MobileSession::query()->where('uuid', $uuid)->first();

        if ($session && $session->device_id === $device->id
            && ($session->last_activity_at ?? $session->started_at)->gte(now()->subMinutes(self::SESSION_TIMEOUT_MINUTES))) {
            return $session;
        }

        $device->increment('sessions_count');

        return MobileSession::query()->create([
            'uuid' => $session ? (string) Str::uuid() : $uuid,
            'device_id' => $device->id,
            'customer_id' => $customer?->id,
            'platform' => $device->platform,
            'app_version' => $device->app_version,
            'screens' => 0,
            'events_count' => 0,
            'duration_seconds' => 0,
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);
    }

    /**
     * Client timestamps (ms) are trusted only within the last day and not in the future.
     *
     * @param  array<string, mixed>  $event
     */
    private function eventTime(array $event, Carbon $now): Carbon
    {
        if (! isset($event['ts']) || ! is_numeric($event['ts'])) {
            return $now;
        }

        $time = Carbon::createFromTimestampMs((int) $event['ts']);

        return $time->isAfter($now) || $time->lt($now->copy()->subDay()) ? $now : $time;
    }

    /**
     * Keep only scalar properties, 20 at most, short values.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, scalar|null>
     */
    private function flatProperties(array $properties): array
    {
        return collect(Arr::where($properties, fn ($value) => is_scalar($value) || $value === null))
            ->take(20)
            ->mapWithKeys(fn ($value, $key) => [Str::limit((string) $key, 40, '') => is_string($value) ? Str::limit($value, 250, '') : $value])
            ->all();
    }
}
