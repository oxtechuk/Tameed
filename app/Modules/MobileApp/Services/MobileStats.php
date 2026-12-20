<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Services;

use App\Models\Car;
use App\Modules\MobileApp\Models\MobileBanner;
use App\Modules\MobileApp\Models\MobileCustomer;
use App\Modules\MobileApp\Models\MobileDevice;
use App\Modules\MobileApp\Models\MobileEvent;
use App\Modules\MobileApp\Models\MobileSession;
use App\Services\Reports\ReportMetrics;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates for the mobile app dashboard (portable SQL: MySQL + SQLite).
 */
class MobileStats
{
    /**
     * @return array<string, mixed>
     */
    public function overview(CarbonInterface $from, CarbonInterface $to): array
    {
        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => $this->totals($from, $to),
            'daily' => $this->daily($from, $to),
            'platforms' => $this->platforms($from, $to),
            'app_versions' => $this->appVersions($from, $to),
            'top_screens' => $this->topScreens($from, $to),
            'top_cars' => $this->topCars($from, $to),
            'top_searches' => $this->topSearches($from, $to),
            'events' => $this->events($from, $to),
            'banners' => $this->banners($from, $to),
            'favorites' => $this->favorites(),
        ];
    }

    /**
     * @return array<string, int|float|null>
     */
    public function totals(CarbonInterface $from, CarbonInterface $to): array
    {
        $sessions = MobileSession::query()->whereBetween('started_at', [$from, $to])->toBase()
            ->selectRaw('count(*) as sessions, count(distinct device_id) as devices, count(distinct customer_id) as customers,
                avg(duration_seconds) as duration, coalesce(sum(screens), 0) as screens')
            ->first();

        $returning = MobileSession::query()->whereBetween('ma_sessions.started_at', [$from, $to])->toBase()
            ->join('ma_devices', 'ma_devices.id', '=', 'ma_sessions.device_id')
            ->where('ma_devices.first_seen_at', '<', $from)
            ->distinct()->count('ma_sessions.device_id');

        $bookings = MobileEvent::query()->whereBetween('created_at', [$from, $to])->where('type', 'booking_created')->toBase()
            ->selectRaw('count(*) as bookings, count(distinct customer_id) as customers')
            ->first();

        $day = ReportMetrics::day('started_at');
        $dailyActive = MobileSession::query()->whereBetween('started_at', [$from, $to])->toBase()
            ->selectRaw("{$day} as day, count(distinct device_id) as devices")
            ->groupByRaw($day)
            ->pluck('devices');
        $days = max(1, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay(), true) + 1);
        $dau = round($dailyActive->sum() / $days, 1);

        $mau = MobileSession::query()->whereBetween('started_at', [$to->copy()->subDays(29)->startOfDay(), $to])->distinct()->count('device_id');

        $total = (int) ($sessions->sessions ?? 0);
        $devices = (int) ($sessions->devices ?? 0);
        $activeCustomers = (int) ($sessions->customers ?? 0);
        $bookingCustomers = (int) ($bookings->customers ?? 0);

        return [
            'customers_total' => MobileCustomer::query()->count(),
            'new_customers' => MobileCustomer::query()->whereBetween('created_at', [$from, $to])->count(),
            'active_customers' => $activeCustomers,
            'installs_total' => MobileDevice::query()->count(),
            'new_devices' => MobileDevice::query()->whereBetween('first_seen_at', [$from, $to])->count(),
            'active_devices' => $devices,
            'returning_rate' => ReportMetrics::rate($returning, $devices),
            'sessions' => $total,
            'avg_duration' => (int) round((float) ($sessions->duration ?? 0)),
            'screens_per_session' => $total > 0 ? round((int) $sessions->screens / $total, 1) : null,
            'dau' => $dau,
            'mau' => $mau,
            'stickiness' => ReportMetrics::rate($dau, $mau),
            'bookings' => (int) ($bookings->bookings ?? 0),
            'conversion_rate' => ReportMetrics::rate($bookingCustomers, $activeCustomers),
        ];
    }

    /**
     * @return list<array{day: string, sessions: int, devices: int, new_customers: int}>
     */
    public function daily(CarbonInterface $from, CarbonInterface $to): array
    {
        $day = ReportMetrics::day('started_at');
        $sessions = MobileSession::query()->whereBetween('started_at', [$from, $to])->toBase()
            ->selectRaw("{$day} as day, count(*) as sessions, count(distinct device_id) as devices")
            ->groupByRaw($day)
            ->get()
            ->keyBy('day');

        $created = ReportMetrics::day('created_at');
        $customers = MobileCustomer::query()->whereBetween('created_at', [$from, $to])->toBase()
            ->selectRaw("{$created} as day, count(*) as total")
            ->groupByRaw($created)
            ->pluck('total', 'day');

        return $sessions->keys()->merge($customers->keys())->unique()->sort()->values()
            ->map(fn ($key) => [
                'day' => (string) $key,
                'sessions' => (int) ($sessions->get($key)->sessions ?? 0),
                'devices' => (int) ($sessions->get($key)->devices ?? 0),
                'new_customers' => (int) ($customers->get($key) ?? 0),
            ])
            ->all();
    }

    /**
     * @return list<array{platform: string, devices: int, sessions: int}>
     */
    public function platforms(CarbonInterface $from, CarbonInterface $to): array
    {
        return MobileSession::query()->whereBetween('started_at', [$from, $to])->toBase()
            ->selectRaw("coalesce(platform, 'unknown') as platform, count(distinct device_id) as devices, count(*) as sessions")
            ->groupBy('platform')
            ->orderByDesc('devices')
            ->get()
            ->map(fn (object $row) => ['platform' => (string) $row->platform, 'devices' => (int) $row->devices, 'sessions' => (int) $row->sessions])
            ->all();
    }

    /**
     * @return list<array{app_version: string, devices: int, sessions: int}>
     */
    public function appVersions(CarbonInterface $from, CarbonInterface $to, int $limit = 10): array
    {
        return MobileSession::query()->whereBetween('started_at', [$from, $to])->toBase()
            ->selectRaw("coalesce(app_version, '-') as app_version, count(distinct device_id) as devices, count(*) as sessions")
            ->groupBy('app_version')
            ->orderByDesc('devices')
            ->limit($limit)
            ->get()
            ->map(fn (object $row) => ['app_version' => (string) $row->app_version, 'devices' => (int) $row->devices, 'sessions' => (int) $row->sessions])
            ->all();
    }

    /**
     * @return list<array{screen: string, views: int, devices: int}>
     */
    public function topScreens(CarbonInterface $from, CarbonInterface $to, int $limit = 15): array
    {
        return MobileEvent::query()->whereBetween('created_at', [$from, $to])->where('type', 'screen_view')->whereNotNull('screen')->toBase()
            ->selectRaw('screen, count(*) as views, count(distinct device_id) as devices')
            ->groupBy('screen')
            ->orderByDesc('views')
            ->limit($limit)
            ->get()
            ->map(fn (object $row) => ['screen' => (string) $row->screen, 'views' => (int) $row->views, 'devices' => (int) $row->devices])
            ->all();
    }

    /**
     * Most viewed cars, with how many were added to favorites and booked from the app.
     *
     * @return list<array{car_id: int, name: string, views: int, devices: int, favorites: int, bookings: int}>
     */
    public function topCars(CarbonInterface $from, CarbonInterface $to, int $limit = 15): array
    {
        $rows = MobileEvent::query()->whereBetween('created_at', [$from, $to])->whereNotNull('car_id')
            ->whereIn('type', ['car_view', 'favorite_add', 'booking_created'])->toBase()
            ->selectRaw("car_id, sum(case when type = 'car_view' then 1 else 0 end) as views, count(distinct case when type = 'car_view' then device_id end) as devices,
                sum(case when type = 'favorite_add' then 1 else 0 end) as favorites, sum(case when type = 'booking_created' then 1 else 0 end) as bookings")
            ->groupBy('car_id')
            ->orderByDesc('views')
            ->limit($limit)
            ->get();

        $names = $this->carNames($rows->pluck('car_id')->all());

        return $rows->map(fn (object $row) => [
            'car_id' => (int) $row->car_id,
            'name' => $names[(int) $row->car_id] ?? '#'.$row->car_id,
            'views' => (int) $row->views,
            'devices' => (int) $row->devices,
            'favorites' => (int) $row->favorites,
            'bookings' => (int) $row->bookings,
        ])->all();
    }

    /**
     * @return list<array{query: string, count: int}>
     */
    public function topSearches(CarbonInterface $from, CarbonInterface $to, int $limit = 15): array
    {
        return MobileEvent::query()->whereBetween('created_at', [$from, $to])->where('type', 'search')->whereNotNull('name')->toBase()
            ->selectRaw('name, count(*) as total')
            ->groupBy('name')
            ->orderByDesc('total')
            ->limit($limit)
            ->get()
            ->map(fn (object $row) => ['query' => (string) $row->name, 'count' => (int) $row->total])
            ->all();
    }

    /**
     * @return list<array{type: string, count: int, devices: int}>
     */
    public function events(CarbonInterface $from, CarbonInterface $to): array
    {
        return MobileEvent::query()->whereBetween('created_at', [$from, $to])->where('type', '!=', 'screen_view')->toBase()
            ->selectRaw('type, count(*) as total, count(distinct device_id) as devices')
            ->groupBy('type')
            ->orderByDesc('total')
            ->limit(20)
            ->get()
            ->map(fn (object $row) => ['type' => (string) $row->type, 'count' => (int) $row->total, 'devices' => (int) $row->devices])
            ->all();
    }

    /**
     * Views, taps and CTR of every banner in the period.
     *
     * @return list<array{id: int, title: string, type: string, placement: string, views: int, clicks: int, ctr: ?float}>
     */
    public function banners(CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = MobileEvent::query()->whereBetween('created_at', [$from, $to])->whereNotNull('banner_id')
            ->whereIn('type', ['banner_view', 'banner_click'])->toBase()
            ->selectRaw("banner_id, sum(case when type = 'banner_view' then 1 else 0 end) as views, sum(case when type = 'banner_click' then 1 else 0 end) as clicks")
            ->groupBy('banner_id')
            ->get()
            ->keyBy('banner_id');

        if ($rows->isEmpty()) {
            return [];
        }

        return MobileBanner::query()->whereIn('id', $rows->keys())->get()
            ->map(function (MobileBanner $banner) use ($rows): array {
                $row = $rows->get($banner->id);

                return [
                    'id' => $banner->id,
                    'title' => (string) ($banner->title['ar'] ?? $banner->title['en'] ?? '#'.$banner->id),
                    'type' => $banner->type,
                    'placement' => $banner->placement,
                    'views' => (int) $row->views,
                    'clicks' => (int) $row->clicks,
                    'ctr' => ReportMetrics::rate((int) $row->clicks, (int) $row->views),
                ];
            })
            ->sortByDesc('clicks')
            ->values()
            ->all();
    }

    /**
     * Cars saved to favorites the most (all time).
     *
     * @return list<array{car_id: int, name: string, customers: int}>
     */
    public function favorites(int $limit = 10): array
    {
        $rows = DB::table('ma_favorites')
            ->selectRaw('car_id, count(*) as customers')
            ->groupBy('car_id')
            ->orderByDesc('customers')
            ->limit($limit)
            ->get();

        $names = $this->carNames($rows->pluck('car_id')->all());

        return $rows->map(fn (object $row) => [
            'car_id' => (int) $row->car_id,
            'name' => $names[(int) $row->car_id] ?? '#'.$row->car_id,
            'customers' => (int) $row->customers,
        ])->all();
    }

    /**
     * @param  list<int|string>  $ids
     * @return array<int, string>
     */
    private function carNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Car::query()->whereIn('id', $ids)->get(['id', 'name'])
            ->mapWithKeys(fn (Car $car) => [$car->id => (string) $car->name])
            ->all();
    }
}
