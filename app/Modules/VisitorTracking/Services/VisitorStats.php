<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Services;

use App\Modules\VisitorTracking\Models\TrackingConsent;
use App\Modules\VisitorTracking\Models\TrackingEvent;
use App\Modules\VisitorTracking\Models\TrackingSession;
use App\Modules\VisitorTracking\Models\TrackingVisitor;
use App\Services\Reports\ReportMetrics;
use Carbon\CarbonInterface;

/**
 * Aggregates for the visitor tracking dashboard and report tab (portable SQL: MySQL + SQLite).
 */
class VisitorStats
{
    /**
     * @return array{visitors: int, new_visitors: int, sessions: int, pageviews: int, avg_duration: int, bounce_rate: ?float, pages_per_session: ?float, leads: int, bookings: int, conversion_rate: ?float}
     */
    public function totals(CarbonInterface $from, CarbonInterface $to): array
    {
        $sessions = TrackingSession::query()->whereBetween('started_at', [$from, $to])->toBase()
            ->selectRaw('count(*) as sessions, count(distinct visitor_id) as visitors, coalesce(sum(pageviews), 0) as pageviews,
                avg(duration_seconds) as duration, sum(case when pageviews <= 1 then 1 else 0 end) as bounces')
            ->first();

        $conversions = TrackingEvent::query()->whereBetween('created_at', [$from, $to])
            ->whereIn('type', ['lead_created', 'booking_created'])->toBase()
            ->selectRaw("sum(case when type = 'lead_created' then 1 else 0 end) as leads, sum(case when type = 'booking_created' then 1 else 0 end) as bookings")
            ->first();

        $total = (int) ($sessions->sessions ?? 0);
        $visitors = (int) ($sessions->visitors ?? 0);
        $leads = (int) ($conversions->leads ?? 0);

        return [
            'visitors' => $visitors,
            'new_visitors' => TrackingVisitor::query()->whereBetween('first_seen_at', [$from, $to])->count(),
            'sessions' => $total,
            'pageviews' => (int) ($sessions->pageviews ?? 0),
            'avg_duration' => (int) round((float) ($sessions->duration ?? 0)),
            'bounce_rate' => ReportMetrics::rate((int) ($sessions->bounces ?? 0), $total),
            'pages_per_session' => $total > 0 ? round((int) $sessions->pageviews / $total, 1) : null,
            'leads' => $leads,
            'bookings' => (int) ($conversions->bookings ?? 0),
            'conversion_rate' => ReportMetrics::rate($leads, $visitors),
        ];
    }

    /**
     * @return array{decisions: int, accept_all: int, reject_all: int, custom: int, analytics_rate: ?float, marketing_rate: ?float}
     */
    public function consent(CarbonInterface $from, CarbonInterface $to): array
    {
        $row = TrackingConsent::query()->whereBetween('created_at', [$from, $to])->toBase()
            ->selectRaw("count(*) as total,
                sum(case when action = 'accept_all' then 1 else 0 end) as accept_all,
                sum(case when action = 'reject_all' then 1 else 0 end) as reject_all,
                sum(case when action = 'custom' then 1 else 0 end) as custom,
                sum(case when analytics = 1 then 1 else 0 end) as analytics,
                sum(case when marketing = 1 then 1 else 0 end) as marketing")
            ->first();

        $total = (int) ($row->total ?? 0);

        return [
            'decisions' => $total,
            'accept_all' => (int) ($row->accept_all ?? 0),
            'reject_all' => (int) ($row->reject_all ?? 0),
            'custom' => (int) ($row->custom ?? 0),
            'analytics_rate' => ReportMetrics::rate((int) ($row->analytics ?? 0), $total),
            'marketing_rate' => ReportMetrics::rate((int) ($row->marketing ?? 0), $total),
        ];
    }

    /**
     * @return list<array{day: string, sessions: int, visitors: int, pageviews: int}>
     */
    public function daily(CarbonInterface $from, CarbonInterface $to): array
    {
        $day = ReportMetrics::day('started_at');

        return TrackingSession::query()->whereBetween('started_at', [$from, $to])->toBase()
            ->selectRaw("{$day} as day, count(*) as sessions, count(distinct visitor_id) as visitors, coalesce(sum(pageviews), 0) as pageviews")
            ->groupByRaw($day)
            ->orderBy('day')
            ->get()
            ->map(fn (object $row) => [
                'day' => (string) $row->day,
                'sessions' => (int) $row->sessions,
                'visitors' => (int) $row->visitors,
                'pageviews' => (int) $row->pageviews,
            ])
            ->all();
    }

    /**
     * Traffic sources, with how many of their visitors became leads.
     *
     * @return list<array{channel: string, sessions: int, visitors: int, leads: int, conversion_rate: ?float}>
     */
    public function channels(CarbonInterface $from, CarbonInterface $to, int $limit = 12): array
    {
        return TrackingSession::query()->whereBetween('vt_sessions.started_at', [$from, $to])->toBase()
            ->join('vt_visitors', 'vt_visitors.id', '=', 'vt_sessions.visitor_id')
            ->selectRaw("coalesce(vt_sessions.channel, '-') as channel, count(*) as sessions, count(distinct vt_sessions.visitor_id) as visitors,
                count(distinct case when vt_visitors.lead_id is not null then vt_sessions.visitor_id end) as leads")
            ->groupBy('vt_sessions.channel')
            ->orderByDesc('sessions')
            ->limit($limit)
            ->get()
            ->map(fn (object $row) => [
                'channel' => (string) $row->channel,
                'sessions' => (int) $row->sessions,
                'visitors' => (int) $row->visitors,
                'leads' => (int) $row->leads,
                'conversion_rate' => ReportMetrics::rate((int) $row->leads, (int) $row->visitors),
            ])
            ->all();
    }

    /**
     * @return list<array{campaign: string, source: string, sessions: int, visitors: int}>
     */
    public function campaigns(CarbonInterface $from, CarbonInterface $to, int $limit = 10): array
    {
        return TrackingSession::query()->whereBetween('started_at', [$from, $to])->whereNotNull('utm_campaign')->toBase()
            ->selectRaw("utm_campaign as campaign, coalesce(utm_source, '-') as source, count(*) as sessions, count(distinct visitor_id) as visitors")
            ->groupBy('utm_campaign', 'utm_source')
            ->orderByDesc('sessions')
            ->limit($limit)
            ->get()
            ->map(fn (object $row) => [
                'campaign' => (string) $row->campaign,
                'source' => (string) $row->source,
                'sessions' => (int) $row->sessions,
                'visitors' => (int) $row->visitors,
            ])
            ->all();
    }

    /**
     * @return list<array{path: string, views: int, visitors: int}>
     */
    public function topPages(CarbonInterface $from, CarbonInterface $to, int $limit = 10): array
    {
        return TrackingEvent::query()->whereBetween('created_at', [$from, $to])->where('type', 'page_view')->whereNotNull('path')->toBase()
            ->selectRaw('path, count(*) as views, count(distinct visitor_id) as visitors')
            ->groupBy('path')
            ->orderByDesc('views')
            ->limit($limit)
            ->get()
            ->map(fn (object $row) => ['path' => (string) $row->path, 'views' => (int) $row->views, 'visitors' => (int) $row->visitors])
            ->all();
    }

    /**
     * Most viewed cars (car_view events: name = car name).
     *
     * @return list<array{name: string, views: int, visitors: int}>
     */
    public function topCars(CarbonInterface $from, CarbonInterface $to, int $limit = 10): array
    {
        return TrackingEvent::query()->whereBetween('created_at', [$from, $to])->where('type', 'car_view')->whereNotNull('name')->toBase()
            ->selectRaw('name, count(*) as views, count(distinct visitor_id) as visitors')
            ->groupBy('name')
            ->orderByDesc('views')
            ->limit($limit)
            ->get()
            ->map(fn (object $row) => ['name' => (string) $row->name, 'views' => (int) $row->views, 'visitors' => (int) $row->visitors])
            ->all();
    }

    /**
     * Every event type except page views (clicks, car views, custom events...).
     *
     * @return list<array{type: string, count: int, visitors: int}>
     */
    public function events(CarbonInterface $from, CarbonInterface $to, int $limit = 15): array
    {
        return TrackingEvent::query()->whereBetween('created_at', [$from, $to])->where('type', '!=', 'page_view')->toBase()
            ->selectRaw('type, count(*) as total, count(distinct visitor_id) as visitors')
            ->groupBy('type')
            ->orderByDesc('total')
            ->limit($limit)
            ->get()
            ->map(fn (object $row) => ['type' => (string) $row->type, 'count' => (int) $row->total, 'visitors' => (int) $row->visitors])
            ->all();
    }

    /**
     * @return list<array{device: string, sessions: int}>
     */
    public function devices(CarbonInterface $from, CarbonInterface $to): array
    {
        return TrackingSession::query()->whereBetween('started_at', [$from, $to])->toBase()
            ->selectRaw("coalesce(device, 'desktop') as device, count(*) as sessions")
            ->groupBy('device')
            ->orderByDesc('sessions')
            ->get()
            ->map(fn (object $row) => ['device' => (string) $row->device, 'sessions' => (int) $row->sessions])
            ->all();
    }

    /**
     * Everything the dashboard shows, in one payload.
     *
     * @return array<string, mixed>
     */
    public function overview(CarbonInterface $from, CarbonInterface $to): array
    {
        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => $this->totals($from, $to),
            'consent' => $this->consent($from, $to),
            'daily' => $this->daily($from, $to),
            'channels' => $this->channels($from, $to),
            'campaigns' => $this->campaigns($from, $to),
            'top_pages' => $this->topPages($from, $to),
            'top_cars' => $this->topCars($from, $to),
            'events' => $this->events($from, $to),
            'devices' => $this->devices($from, $to),
        ];
    }
}
