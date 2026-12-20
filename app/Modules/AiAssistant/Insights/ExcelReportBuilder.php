<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Insights;

use App\Models\Employee;
use App\Models\Lead;
use App\Modules\AiAssistant\Models\AssistantConversation;
use App\Modules\AiAssistant\Models\AssistantReport;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportSection;
use App\Services\Reports\ReportService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Excel workbook (all editions) built from the reports page sections and the leads list:
 * a summary sheet with every KPI, then one sheet per table. The ReportFilters passed in are
 * already scoped, so an employee without full access only exports their own numbers and leads.
 */
class ExcelReportBuilder
{
    public const KIND = 'excel';

    /** Pseudo-section: the leads list of the period. */
    public const LEADS = 'leads';

    private const MAX_LEAD_ROWS = 5000;

    public function __construct(
        private readonly ReportRegistry $registry,
        private readonly ReportService $reports,
    ) {}

    /**
     * What this employee may export: report sections + the leads list, keyed by key.
     *
     * @return array<string, string>
     */
    public function availableSections(Employee $employee, bool $canViewAll): array
    {
        $sections = array_map(fn (ReportSection $section) => $section->label(), $this->registry->visibleTo($employee, $canViewAll));

        return $sections + [self::LEADS => 'قائمة العملاء'];
    }

    /**
     * @param  list<string>  $sections  keys from availableSections(); unknown keys are ignored
     */
    public function build(
        Employee $employee,
        ?AssistantConversation $conversation,
        ReportFilters $period,
        bool $canViewAll,
        array $sections,
        ?string $title = null,
    ): AssistantReport {
        $available = $this->availableSections($employee, $canViewAll);
        $sections = array_values(array_unique(array_filter($sections, fn (string $key) => isset($available[$key]))));
        if ($sections === []) {
            $sections = isset($available['overview']) ? ['overview'] : [self::LEADS];
        }

        $title = trim((string) $title) !== '' ? mb_substr(trim((string) $title), 0, 150) : 'تقرير '.implode(' + ', array_map(fn (string $key) => $available[$key], $sections));
        $scope = $period->scopedToSelf ? 'أرقام '.$employee->name.' فقط' : 'كل الشركة';

        $book = new XlsxWriter;
        $summary = [
            [['v' => $title, 's' => XlsxWriter::STYLE_TITLE]],
            [['v' => "الفترة: {$period->from->toDateString()} → {$period->to->toDateString()}  ·  النطاق: {$scope}", 's' => XlsxWriter::STYLE_MUTED]],
            [['v' => 'أُنشئ بواسطة '.$employee->name.' في '.now()->format('Y-m-d H:i').' — سالم', 's' => XlsxWriter::STYLE_MUTED]],
        ];
        $tableSheets = [];

        foreach ($sections as $key) {
            if ($key === self::LEADS) {
                [$rows, $count] = $this->leadRows($period);
                $tableSheets[] = ['name' => 'العملاء', 'rows' => $rows];
                $summary[] = [];
                $summary[] = [['v' => 'قائمة العملاء', 's' => XlsxWriter::STYLE_SECTION]];
                $summary[] = ['عدد العملاء في الفترة', ['v' => $count, 's' => XlsxWriter::STYLE_INTEGER]];

                continue;
            }

            $section = $this->registry->find($key);
            if (! $section) {
                continue;
            }

            $payload = $this->reports->run($section, $period);

            if ($payload['kpis'] !== []) {
                $summary[] = [];
                $summary[] = [['v' => $payload['label'], 's' => XlsxWriter::STYLE_SECTION]];
                $summary[] = $this->header(['المؤشر', 'القيمة', 'الفترة السابقة', 'التغير']);
                foreach ($payload['kpis'] as $kpi) {
                    $summary[] = [
                        $kpi['label'],
                        $this->cell($kpi['value'], $kpi['format']),
                        $this->cell($kpi['previous'], $kpi['format']),
                        $this->change($kpi['change'], $kpi['format']),
                    ];
                }
            }

            foreach ($payload['tables'] as $table) {
                $rows = [$this->header(array_column($table['columns'], 'label'))];
                foreach ($table['rows'] as $row) {
                    $rows[] = array_map(fn (array $column) => $this->cell($row[$column['key']] ?? null, $column['format'] ?? 'text'), $table['columns']);
                }
                $tableSheets[] = ['name' => $payload['label'].' - '.$table['title'], 'rows' => $rows];
            }
        }

        $book->addSheet('الملخص', $summary);
        foreach ($tableSheets as $sheet) {
            $book->addSheet($sheet['name'], $sheet['rows'], 1);
        }

        $path = 'ai-reports/'.now()->format('Y/m').'/'.Str::uuid().'.xlsx';
        Storage::disk('local')->put($path, $book->toString());

        return AssistantReport::create([
            'employee_id' => $employee->id,
            'conversation_id' => $conversation?->id,
            'kind' => self::KIND,
            'title' => $title,
            'params' => [
                'from' => $period->from->toDateString(),
                'to' => $period->to->toDateString(),
                'sections' => $sections,
                'scope' => $period->scopedToSelf ? 'own' : 'company',
                'sheets' => $book->sheetCount(),
            ],
            'path' => $path,
            'size' => (int) Storage::disk('local')->size($path),
        ]);
    }

    /**
     * @return array{0: list<list<mixed>>, 1: int}
     */
    private function leadRows(ReportFilters $period): array
    {
        $query = $period->leads()->with(['assignedTo:id,name', 'contactSource:id,name', 'car']);
        $count = (clone $query)->count();

        $rows = [$this->header(['رقم العميل', 'الاسم', 'الجوال', 'البريد الإلكتروني', 'المصدر', 'الحالة', 'المسؤول', 'السيارة', 'الحملة', 'تاريخ البدء', 'تاريخ الإضافة'])];

        $query->latest('leads.id')->limit(self::MAX_LEAD_ROWS)->get()->each(function (Lead $lead) use (&$rows): void {
            $rows[] = [
                ['v' => $lead->id, 's' => XlsxWriter::STYLE_INTEGER],
                $lead->client_name,
                $lead->client_phone,
                $lead->client_email,
                $lead->contactSource?->name,
                $lead->status_label,
                $lead->assignedTo?->name ?? 'غير مسند',
                $lead->car?->name,
                $lead->utm_campaign,
                $lead->started_at?->toDateString(),
                $lead->created_at?->format('Y-m-d H:i'),
            ];
        });

        if ($count > self::MAX_LEAD_ROWS) {
            $rows[] = [];
            $rows[] = [['v' => 'تم تصدير أحدث '.self::MAX_LEAD_ROWS.' عميل من '.$count.'. قلّل الفترة لتصدير الباقي.', 's' => XlsxWriter::STYLE_MUTED]];
        }

        return [$rows, $count];
    }

    /**
     * @param  list<string>  $labels
     * @return list<array{v: string, s: int}>
     */
    private function header(array $labels): array
    {
        return array_map(fn (string $label) => ['v' => $label, 's' => XlsxWriter::STYLE_HEADER], $labels);
    }

    /**
     * @return array{v: mixed, s: int}|string|null
     */
    private function cell(mixed $value, string $format): array|string|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_int($value) && ! is_float($value)) {
            return is_numeric($value) && $format !== 'text' ? $this->cell($value + 0, $format) : (string) $value;
        }

        return match ($format) {
            'percent' => ['v' => $value, 's' => XlsxWriter::STYLE_PERCENT],
            'money' => ['v' => round((float) $value), 's' => XlsxWriter::STYLE_INTEGER],
            default => ['v' => $value, 's' => is_float($value) && floor($value) !== $value ? XlsxWriter::STYLE_DECIMAL : XlsxWriter::STYLE_INTEGER],
        };
    }

    /** Previous-period change: points for rates, % otherwise. */
    private function change(int|float|null $change, string $format): ?string
    {
        if ($change === null) {
            return null;
        }

        return ($change >= 0 ? '▲ ' : '▼ ').abs($change).($format === 'percent' ? ' نقطة' : '%');
    }
}
