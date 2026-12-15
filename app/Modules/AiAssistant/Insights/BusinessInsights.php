<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Insights;

use App\Models\Booking;
use App\Models\Car;
use App\Models\Employee;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Numbers behind the internal assistant's analysis: monthly series + forecasts,
 * lost/rejected booking reasons, campaign performance and campaign outlook.
 *
 * Everything aggregates in SQL and respects the ReportFilters scope (a sales rep
 * without "manage-reports" only ever gets their own bookings and leads).
 */
class BusinessInsights
{
    public const METRICS = [
        'revenue' => 'الإيراد (صافي العمولة من الصفقات المكسوبة)',
        'sales_value' => 'قيمة المبيعات المكسوبة',
        'won' => 'عدد الصفقات المكسوبة',
        'bookings' => 'عدد طلبات الشراء/التمويل',
        'leads' => 'عدد العملاء المحتملين',
    ];

    private const MONEY_METRICS = ['revenue', 'sales_value'];

    public function __construct(private readonly Forecaster $forecaster) {}

    /**
     * Complete months only (the current month is still running), oldest first, zero-filled.
     * Won/revenue are counted in the month the deal closed, bookings/leads in the month they arrived.
     *
     * @return list<array{month: string, value: float}>
     */
    public function monthlySeries(string $metric, ReportFilters $scope, int $months): array
    {
        $end = CarbonImmutable::now()->startOfMonth()->subDay()->endOfDay();
        $start = $end->startOfMonth()->subMonths(max(1, $months) - 1)->startOfMonth();
        $filters = new ReportFilters($start, $end, $scope->employeeId, $scope->brandId, $scope->scopedToSelf);

        $closedAt = 'coalesce(bookings.delivered_at, bookings.updated_at)';

        [$query, $dateColumn, $aggregate] = match ($metric) {
            'leads' => [$filters->leads(), 'leads.created_at', 'count(*)'],
            'bookings' => [$filters->bookings(), 'bookings.created_at', 'count(*)'],
            'won' => [$this->closedWon($filters, $closedAt), $closedAt, 'count(*)'],
            'revenue' => [$this->closedWon($filters, $closedAt), $closedAt, 'coalesce(sum(bookings.net_commission), 0)'],
            'sales_value' => [$this->closedWon($filters, $closedAt), $closedAt, 'coalesce(sum(bookings.total_price), 0)'],
            default => throw new \InvalidArgumentException("Unknown metric {$metric}"),
        };

        $month = ReportMetrics::month($dateColumn);
        $rows = $query->toBase()
            ->selectRaw("{$month} as month, {$aggregate} as value")
            ->groupByRaw($month)
            ->pluck('value', 'month');

        $series = [];
        for ($cursor = $start; $cursor <= $end; $cursor = $cursor->addMonth()) {
            $key = $cursor->format('Y-m');
            $series[] = ['month' => $key, 'value' => round((float) ($rows[$key] ?? 0), 2)];
        }

        return $series;
    }

    /**
     * @return array<string, mixed>
     */
    public function forecast(string $metric, int $monthsAhead, int $historyMonths, ReportFilters $scope): array
    {
        $history = $this->monthlySeries($metric, $scope, $historyMonths);

        // Ignore leading empty months (before the showroom started using the system).
        while (count($history) > 1 && $history[0]['value'] == 0.0) {
            array_shift($history);
        }

        $lastMonth = CarbonImmutable::createFromFormat('!Y-m', end($history)['month']);
        $future = array_map(fn (int $h) => $lastMonth->addMonths($h), range(1, max(1, $monthsAhead)));

        $result = $this->forecaster->forecast(
            array_column($history, 'value'),
            count($future),
            array_map(fn (array $row) => (int) substr($row['month'], 5, 2), $history),
            array_map(fn (CarbonImmutable $month) => $month->month, $future),
        );

        $points = array_map(fn (CarbonImmutable $month, array $point) => ['month' => $month->format('Y-m')] + $point, $future, $result['points']);

        $forecastTotal = round(array_sum(array_column($points, 'value')), 2);
        $recent = array_slice(array_column($history, 'value'), -count($points));
        $recentTotal = round(array_sum($recent), 2);

        return [
            'metric' => $metric,
            'metric_label' => self::METRICS[$metric],
            'is_money' => in_array($metric, self::MONEY_METRICS, true),
            'currency' => 'SAR',
            'method' => $result['method'],
            'history_months_used' => count($history),
            'confidence' => match (true) {
                count($history) >= 24 => 'high',
                count($history) >= 9 => 'medium',
                default => 'low',
            },
            'history' => array_slice($history, -18),
            'forecast' => $points,
            'forecast_total' => $forecastTotal,
            'same_length_recent_total' => $recentTotal,
            'change_vs_recent_percent' => $recentTotal > 0 ? round(($forecastTotal - $recentTotal) / $recentTotal * 100, 1) : null,
            'current_month_to_date' => $this->monthToDate($metric, $scope),
            'notes' => 'توقع إحصائي من بيانات النظام (اتجاه + موسمية عند توفر سنتين). النطاق (low-high) يغطي ~80% من الاحتمالات. لا يشمل أحداثاً خارجية مثل حملات جديدة أو تغيير أسعار البنوك.',
        ];
    }

    /**
     * Why bookings are lost / rejected in a period, with the main breakdowns.
     *
     * @return array<string, mixed>
     */
    public function lostReasons(ReportFilters $filters, bool $includeTeam): array
    {
        $totals = $filters->bookings()->toBase()->selectRaw(ReportMetrics::bookingAggregates())->first();
        $previous = $filters->previous();

        $byStatus = $this->lostByStatus($filters);
        $previousByStatus = $this->lostByStatus($previous);
        $lostTotal = array_sum($byStatus);

        $reasons = [];
        foreach ($byStatus as $status => $count) {
            $reasons[] = [
                'status' => $status,
                'reason' => Booking::STATUSES[$status]['label'] ?? $status,
                'is_bank_rejection' => str_starts_with($status, 'lost_rejected') || $status === 'rejected',
                'count' => $count,
                'share_of_lost_percent' => ReportMetrics::rate($count, $lostTotal),
                'previous_period_count' => $previousByStatus[$status] ?? 0,
            ];
        }
        usort($reasons, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        $bankRejected = array_sum(array_map(fn (array $r) => $r['is_bank_rejection'] ? $r['count'] : 0, $reasons));

        return [
            'range' => ['from' => $filters->from->toDateString(), 'to' => $filters->to->toDateString()],
            'bookings' => (int) ($totals->total ?? 0),
            'won' => (int) ($totals->won ?? 0),
            'lost' => (int) ($totals->lost ?? 0),
            'win_rate_percent' => ReportMetrics::winRate((int) ($totals->won ?? 0), (int) ($totals->lost ?? 0)),
            'bank_rejections' => $bankRejected,
            'bank_rejection_share_of_lost_percent' => ReportMetrics::rate($bankRejected, $lostTotal),
            'previous_period' => ['from' => $previous->from->toDateString(), 'to' => $previous->to->toDateString(), 'lost' => array_sum($previousByStatus)],
            'reasons' => $reasons,
            'by_channel' => $this->lostBreakdown($filters, "coalesce(nullif(bookings.marketing_channel, ''), nullif(bookings.utm_source, ''), 'غير محدد')"),
            'by_car' => $this->lostByCar($filters),
            'by_employee' => $includeTeam ? $this->lostByEmployee($filters) : null,
            'finance_profile' => $this->financeProfile($filters),
        ];
    }

    /**
     * Campaign (utm_campaign) performance, optionally filtered by a name fragment.
     *
     * @return array{campaigns: list<array<string, mixed>>, benchmark: array<string, mixed>}
     */
    public function campaigns(ReportFilters $filters, ?string $search = null, int $limit = 20): array
    {
        $won = ReportMetrics::isWon();
        $lost = ReportMetrics::isLost();

        $rows = $this->withCampaign($filters->bookings())
            ->when($search, fn (Builder $q, string $term) => $q->where('bookings.utm_campaign', 'like', '%'.$term.'%'))
            ->toBase()
            ->selectRaw("bookings.utm_campaign as campaign, max(bookings.marketing_channel) as channel, count(*) as total,
                sum(case when {$won} then 1 else 0 end) as won, sum(case when {$lost} then 1 else 0 end) as lost,
                sum(case when {$won} then coalesce(bookings.net_commission, 0) else 0 end) as commission,
                min(bookings.created_at) as first_seen, max(bookings.created_at) as last_seen")
            ->groupBy('bookings.utm_campaign')
            ->orderByDesc('total')
            ->limit(max(1, min(50, $limit)))
            ->get();

        $leads = $filters->leads()->whereIn('leads.utm_campaign', $rows->pluck('campaign'))->toBase()
            ->selectRaw('leads.utm_campaign as campaign, count(*) as total')
            ->groupBy('leads.utm_campaign')
            ->pluck('total', 'campaign');

        $campaigns = $rows->map(fn (object $row) => [
            'campaign' => (string) $row->campaign,
            'channel' => $row->channel ?: null,
            'leads' => (int) ($leads[$row->campaign] ?? 0),
            'bookings' => (int) $row->total,
            'won' => (int) $row->won,
            'lost' => (int) $row->lost,
            'open' => (int) $row->total - (int) $row->won - (int) $row->lost,
            'win_rate_percent' => ReportMetrics::winRate((int) $row->won, (int) $row->lost),
            'commission' => round((float) $row->commission, 2),
            'first_seen' => substr((string) $row->first_seen, 0, 10),
            'last_seen' => substr((string) $row->last_seen, 0, 10),
        ])->all();

        return ['campaigns' => $campaigns, 'benchmark' => $this->campaignBenchmark($filters)];
    }

    /**
     * Outlook for a (new or running) campaign from the history of similar past campaigns.
     * A campaign "succeeds" when both its win rate and its bookings reach the median campaign's.
     *
     * @return array<string, mixed>
     */
    public function predictCampaign(string $name, ?string $channel, ReportFilters $filters): array
    {
        $all = $this->campaigns($filters, null, 50)['campaigns'];
        $benchmark = $this->campaignBenchmark($filters);

        if ($all === []) {
            return [
                'campaign' => $name,
                'verdict' => 'insufficient_data',
                'note' => 'لا توجد حملات سابقة مسجّلة (utm_campaign) في الفترة لبناء توقع. تأكد أن روابط الإعلانات فيها utm_campaign.',
            ];
        }

        $tokens = $this->tokens($name);
        $existing = collect($all)->first(fn (array $c) => mb_strtolower($c['campaign']) === mb_strtolower(trim($name)));

        $scored = collect($all)
            ->reject(fn (array $c) => $existing !== null && $c['campaign'] === $existing['campaign'])
            ->map(function (array $c) use ($tokens, $channel) {
                $other = $this->tokens($c['campaign']);
                $union = count(array_unique([...$tokens, ...$other]));
                $score = $union > 0 ? count(array_intersect($tokens, $other)) / $union : 0.0;
                if ($channel && $c['channel'] && str_contains(mb_strtolower((string) $c['channel']), mb_strtolower($channel))) {
                    $score += 0.25;
                }

                return $c + ['similarity' => round($score, 2)];
            })
            ->filter(fn (array $c) => $c['similarity'] > 0)
            ->sortByDesc('similarity')
            ->take(8)
            ->values();

        // Nothing similar by name or channel: compare with every campaign (weak evidence).
        $basis = $scored->isNotEmpty() ? 'similar_campaigns' : 'all_campaigns';
        $pool = $scored->isNotEmpty() ? $scored : collect($all);

        $priorRate = ($benchmark['overall_win_rate_percent'] ?? 0) / 100;
        $won = $pool->sum('won');
        $closed = $won + $pool->sum('lost');
        $strength = 10;
        $expectedWinRate = ($won + $strength * $priorRate) / max(1, $closed + $strength);

        $medianRate = ($benchmark['median_win_rate_percent'] ?? 0) / 100;
        $medianBookings = (float) ($benchmark['median_bookings'] ?? 0);
        $successes = $pool->filter(fn (array $c) => ($c['win_rate_percent'] ?? 0) / 100 >= $medianRate && $c['bookings'] >= $medianBookings)->count();
        $probability = ($successes + 1) / ($pool->count() + 2); // Laplace smoothing

        $confidence = match (true) {
            $basis === 'all_campaigns' || $closed < 10 => 'low',
            $closed < 30 => 'medium',
            default => 'high',
        };

        return [
            'campaign' => $name,
            'already_running' => $existing,
            'basis' => $basis,
            'similar_campaigns' => $scored->all(),
            'expected_win_rate_percent' => round($expectedWinRate * 100, 1),
            'expected_bookings_per_campaign' => round($pool->avg('bookings') ?? 0, 1),
            'expected_commission_per_campaign' => round($pool->avg('commission') ?? 0, 2),
            'success_probability_percent' => round($probability * 100),
            'verdict' => match (true) {
                $probability >= 0.6 => 'likely_success',
                $probability <= 0.4 => 'likely_underperform',
                default => 'uncertain',
            },
            'confidence' => $confidence,
            'benchmark' => $benchmark,
            'channel_win_rates' => $this->lostBreakdown($filters, "coalesce(nullif(bookings.marketing_channel, ''), 'غير محدد')"),
            'success_definition' => 'النجاح = نسبة إغلاق وعدد طلبات لا يقلّان عن الحملة المتوسطة (الوسيط) في نفس الفترة.',
            'note' => 'تقدير إحصائي من أداء حملات سابقة متشابهة بالاسم/المنصة، وليس ضماناً. الجودة الفعلية تعتمد على الاستهداف والعرض والميزانية.',
        ];
    }

    /**
     * Snapshot of the period's headline numbers (used by the PDF).
     *
     * @return array<string, int|float|null>
     */
    public function headline(ReportFilters $filters): array
    {
        $row = $filters->bookings()->toBase()->selectRaw(ReportMetrics::bookingAggregates())->first();

        return [
            'leads' => $filters->leads()->count(),
            'bookings' => (int) ($row->total ?? 0),
            'won' => (int) ($row->won ?? 0),
            'lost' => (int) ($row->lost ?? 0),
            'win_rate_percent' => ReportMetrics::winRate((int) ($row->won ?? 0), (int) ($row->lost ?? 0)),
            'commission' => round((float) ($row->commission ?? 0), 2),
        ];
    }

    /**
     * @return Builder<Booking>
     */
    private function closedWon(ReportFilters $filters, string $closedAt): Builder
    {
        return $filters->bookingsNow()
            ->whereRaw(ReportMetrics::isWon())
            ->whereBetween(DB::raw($closedAt), $filters->range());
    }

    private function monthToDate(string $metric, ReportFilters $scope): float
    {
        $filters = new ReportFilters(CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->endOfDay(), $scope->employeeId, $scope->brandId, $scope->scopedToSelf);
        $closedAt = 'coalesce(bookings.delivered_at, bookings.updated_at)';

        return round((float) match ($metric) {
            'leads' => $filters->leads()->count(),
            'bookings' => $filters->bookings()->count(),
            'won' => $this->closedWon($filters, $closedAt)->count(),
            'revenue' => $this->closedWon($filters, $closedAt)->sum('bookings.net_commission'),
            'sales_value' => $this->closedWon($filters, $closedAt)->sum('bookings.total_price'),
            default => 0,
        }, 2);
    }

    /**
     * @return array<string, int>
     */
    private function lostByStatus(ReportFilters $filters): array
    {
        return $filters->bookings()
            ->whereIn('bookings.status', ReportMetrics::lostStatuses())
            ->toBase()
            ->selectRaw('bookings.status as status, count(*) as total')
            ->groupBy('bookings.status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lostBreakdown(ReportFilters $filters, string $groupExpression): array
    {
        return $filters->bookings()->toBase()
            ->selectRaw("{$groupExpression} as label, ".ReportMetrics::bookingAggregates())
            ->groupByRaw($groupExpression)
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn (object $row) => [
                'label' => (string) $row->label,
                'bookings' => (int) $row->total,
                'won' => (int) $row->won,
                'lost' => (int) $row->lost,
                'win_rate_percent' => ReportMetrics::winRate((int) $row->won, (int) $row->lost),
                'lost_rate_percent' => ReportMetrics::rate((int) $row->lost, (int) $row->total),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lostByCar(ReportFilters $filters): array
    {
        $rows = $filters->bookings()->whereNotNull('bookings.car_id')->toBase()
            ->selectRaw('bookings.car_id, '.ReportMetrics::bookingAggregates())
            ->groupBy('bookings.car_id')
            ->orderByDesc('lost')
            ->limit(8)
            ->get();

        $names = Car::query()->whereIn('id', $rows->pluck('car_id'))->get(['id', 'name'])
            ->mapWithKeys(fn (Car $car) => [$car->id => $car->getTranslation('name', 'ar', false) ?: $car->getTranslation('name', 'en', false)]);

        return $rows->map(fn (object $row) => [
            'car' => (string) ($names[$row->car_id] ?? "#{$row->car_id}"),
            'bookings' => (int) $row->total,
            'lost' => (int) $row->lost,
            'lost_rate_percent' => ReportMetrics::rate((int) $row->lost, (int) $row->total),
        ])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lostByEmployee(ReportFilters $filters): array
    {
        $rows = $filters->bookings()->whereNotNull('bookings.assigned_to')->toBase()
            ->selectRaw('bookings.assigned_to, '.ReportMetrics::bookingAggregates())
            ->groupBy('bookings.assigned_to')
            ->orderByDesc('lost')
            ->limit(10)
            ->get();

        $names = Employee::query()->whereIn('id', $rows->pluck('assigned_to'))->pluck('name', 'id');

        return $rows->map(fn (object $row) => [
            'employee' => (string) ($names[$row->assigned_to] ?? "#{$row->assigned_to}"),
            'bookings' => (int) $row->total,
            'won' => (int) $row->won,
            'lost' => (int) $row->lost,
            'win_rate_percent' => ReportMetrics::winRate((int) $row->won, (int) $row->lost),
        ])->all();
    }

    /**
     * Average deal profile of won vs bank-rejected bookings (high installments / low down payments show up here).
     *
     * @return array<string, array<string, float|int|null>>
     */
    private function financeProfile(ReportFilters $filters): array
    {
        $rejected = array_values(array_filter(ReportMetrics::lostStatuses(), fn (string $s) => str_starts_with($s, 'lost_rejected') || $s === 'rejected'));
        $profile = fn (Builder $query) => (array) $query->toBase()->selectRaw(
            'count(*) as count, avg(bookings.monthly_installment) as avg_monthly_installment, avg(bookings.down_payment) as avg_down_payment,
             avg(bookings.total_price) as avg_total_price, avg(bookings.duration_years) as avg_duration_years'
        )->first();

        $clean = fn (array $row) => array_map(fn ($v) => $v === null ? null : round((float) $v, 1), $row);

        return [
            'won' => $clean($profile($filters->bookings()->whereRaw(ReportMetrics::isWon()))),
            'bank_rejected' => $clean($profile($filters->bookings()->whereIn('bookings.status', $rejected))),
        ];
    }

    /**
     * @return array<string, float|int|null>
     */
    private function campaignBenchmark(ReportFilters $filters): array
    {
        $won = ReportMetrics::isWon();
        $lost = ReportMetrics::isLost();

        $rows = $this->withCampaign($filters->bookings())->toBase()
            ->selectRaw("bookings.utm_campaign as campaign, count(*) as total, sum(case when {$won} then 1 else 0 end) as won, sum(case when {$lost} then 1 else 0 end) as lost")
            ->groupBy('bookings.utm_campaign')
            ->get();

        $rates = $rows->map(fn (object $r) => ReportMetrics::winRate((int) $r->won, (int) $r->lost))->filter(fn ($r) => $r !== null)->sort()->values();
        $bookings = $rows->pluck('total')->map(fn ($t) => (int) $t)->sort()->values();
        $median = fn ($list) => $list->isEmpty() ? null : (float) $list->median();

        return [
            'campaigns' => $rows->count(),
            'overall_win_rate_percent' => ReportMetrics::winRate((int) $rows->sum('won'), (int) $rows->sum('lost')),
            'median_win_rate_percent' => $median($rates),
            'median_bookings' => $median($bookings),
        ];
    }

    /**
     * @param  Builder<Booking>  $query
     * @return Builder<Booking>
     */
    private function withCampaign(Builder $query): Builder
    {
        return $query->whereNotNull('bookings.utm_campaign')->where('bookings.utm_campaign', '!=', '');
    }

    /**
     * @return list<string>
     */
    private function tokens(string $name): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($parts, fn (string $part) => mb_strlen($part) >= 2)));
    }
}
