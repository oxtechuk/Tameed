<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Modules\AiAssistant\Tools\ToolContext;
use App\Modules\AiAssistant\Tools\ToolResult;
use App\Services\Reports\ReportRegistry;
use App\Services\Reports\ReportSection;
use App\Services\Reports\ReportService;

/**
 * Any tab of the admin reports page (same numbers, same visibility rules).
 */
class GetReportTool extends InternalTool
{
    private const MAX_ROWS = 15;

    public function __construct(
        private readonly ReportRegistry $registry,
        private readonly ReportService $reports,
    ) {}

    public function name(): string
    {
        return 'get_report';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'تقرير جاهز من صفحة التقارير مع مقارنة بالفترة السابقة. الأقسام: overview (نظرة عامة: طلبات، مكسوب، عمولة، نسبة إغلاق)، team (أداء الموظفين)، cars (السيارات)، brands (الماركات)، channels (المنصات والحملات الإعلانية)، crm (العملاء والمتابعات)، trend (الاتجاه اليومي/الشهري)، وأقسام الموديولات المفعّلة.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'section' => ['type' => 'STRING', 'description' => 'مفتاح القسم، مثل overview أو team أو channels.'],
                    ...$this->periodParameters(),
                ],
                'required' => ['section'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $visible = $context->employee ? $this->registry->visibleTo($context->employee, $context->canViewAll) : [];
        $section = $visible[(string) ($args['section'] ?? '')] ?? null;

        if (! $section instanceof ReportSection) {
            return ToolResult::error('القسم غير متاح. الأقسام المتاحة: '.implode('، ', array_keys($visible)));
        }

        $payload = $this->reports->run($section, $this->filters($args, $context));

        $kpis = array_map(fn (array $kpi) => [
            'label' => $kpi['label'],
            'value' => $kpi['value'],
            'previous_period' => $kpi['previous'],
            'change' => $kpi['change'],
            'format' => $kpi['format'],
        ], $payload['kpis']);

        $tables = array_map(fn (array $table) => [
            'title' => $table['title'],
            'columns' => array_column($table['columns'], 'label', 'key'),
            'rows' => array_slice($table['rows'], 0, self::MAX_ROWS),
            'total_rows' => count($table['rows']),
        ], $payload['tables']);

        $charts = array_map(fn (array $chart) => [
            'title' => $chart['title'],
            'points' => array_slice($chart['points'], -24),
        ], $payload['charts']);

        return new ToolResult(
            [
                'section' => $payload['label'],
                'range' => $payload['range'],
                'scope' => $context->canViewAll ? 'company' : 'own_work_only',
                'kpis' => $kpis,
                'tables' => $tables,
                'charts' => $tables === [] ? $charts : [],
            ],
            ['type' => 'kpis', 'title' => $payload['label'], 'range' => $payload['range'], 'kpis' => $payload['kpis']],
        );
    }
}
