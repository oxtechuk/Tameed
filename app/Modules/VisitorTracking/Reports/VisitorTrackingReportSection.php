<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Reports;

use App\Models\Employee;
use App\Modules\VisitorTracking\Services\VisitorStats;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportSection;

/**
 * "Website visitors" tab of the reports page (registered only while the module is enabled).
 */
class VisitorTrackingReportSection extends ReportSection
{
    public function __construct(private readonly VisitorStats $stats) {}

    public function key(): string
    {
        return 'visitor-tracking';
    }

    public function label(): string
    {
        return 'زوار الموقع';
    }

    public function icon(): string
    {
        return 'users';
    }

    public function order(): int
    {
        return 95;
    }

    public function visibleTo(Employee $employee, bool $canViewAll): bool
    {
        return $canViewAll;
    }

    public function kpiDefinitions(): array
    {
        return [
            'visitors' => ['label' => 'الزوار', 'format' => 'number'],
            'sessions' => ['label' => 'الزيارات', 'format' => 'number'],
            'pageviews' => ['label' => 'مشاهدات الصفحات', 'format' => 'number'],
            'bounce_rate' => ['label' => 'نسبة الارتداد', 'format' => 'percent', 'hint' => 'زيارات بصفحة واحدة فقط', 'lower_is_better' => true],
            'avg_duration' => ['label' => 'متوسط مدة الزيارة', 'format' => 'seconds'],
            'leads' => ['label' => 'زوار سجلوا طلب', 'format' => 'number'],
            'conversion_rate' => ['label' => 'نسبة التحويل', 'format' => 'percent', 'hint' => 'الزوار اللي صاروا عملاء ÷ كل الزوار'],
        ];
    }

    public function kpiValues(ReportFilters $filters): array
    {
        [$from, $to] = $filters->range();
        $totals = $this->stats->totals($from, $to);

        return array_intersect_key($totals, $this->kpiDefinitions());
    }

    public function details(ReportFilters $filters): array
    {
        [$from, $to] = $filters->range();

        return [
            'charts' => [
                $this->chart('visits_daily', 'الزيارات يومياً', 'line', [
                    ['key' => 'sessions', 'label' => 'زيارات'],
                    ['key' => 'visitors', 'label' => 'زوار'],
                ], array_map(fn (array $row) => [
                    'label' => $row['day'],
                    'values' => ['sessions' => $row['sessions'], 'visitors' => $row['visitors']],
                ], $this->stats->daily($from, $to))),
            ],
            'tables' => [
                $this->table('channels', 'مصادر الزيارات', [
                    ['key' => 'channel', 'label' => 'المصدر'],
                    ['key' => 'sessions', 'label' => 'زيارات', 'format' => 'number'],
                    ['key' => 'visitors', 'label' => 'زوار', 'format' => 'number'],
                    ['key' => 'leads', 'label' => 'صاروا عملاء', 'format' => 'number'],
                    ['key' => 'conversion_rate', 'label' => 'نسبة التحويل', 'format' => 'percent'],
                ], $this->stats->channels($from, $to)),
                $this->table('top_cars', 'أكثر السيارات مشاهدة', [
                    ['key' => 'name', 'label' => 'السيارة'],
                    ['key' => 'views', 'label' => 'مشاهدات', 'format' => 'number'],
                    ['key' => 'visitors', 'label' => 'زوار', 'format' => 'number'],
                ], $this->stats->topCars($from, $to)),
            ],
        ];
    }
}
