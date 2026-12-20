<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Modules\AiAssistant\Insights\ExcelReportBuilder;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Modules\AiAssistant\Tools\ToolResult;

/**
 * All editions: an Excel workbook of report sections and/or the leads list, scoped like the reports page.
 */
class ExportExcelTool extends InternalTool
{
    public function __construct(private readonly ExcelReportBuilder $builder) {}

    public function name(): string
    {
        return 'export_excel';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'ينشئ ملف Excel (xlsx) قابل للتحميل: ورقة ملخص بكل المؤشرات ومقارنتها بالفترة السابقة، ثم ورقة لكل جدول. الأقسام: overview, team, cars, brands, channels, crm, trend، وleads (قائمة العملاء بالتفصيل). استدعِها فقط إذا طلب المستخدم Excel أو شيت أو تصدير البيانات.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'sections' => ['type' => 'STRING', 'description' => 'مفاتيح الأقسام مفصولة بفاصلة، مثل "overview,leads" (الافتراضي overview).'],
                    'title' => ['type' => 'STRING', 'description' => 'عنوان الملف (اختياري).'],
                    ...$this->periodParameters(),
                ],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        if ($context->employee === null) {
            return ToolResult::error('غير متاح.');
        }

        $available = $this->builder->availableSections($context->employee, $context->canViewAll);
        $requested = array_values(array_filter(array_map('trim', explode(',', (string) ($args['sections'] ?? 'overview')))));
        $unknown = array_diff($requested, array_keys($available));
        if ($requested !== [] && count($unknown) === count($requested)) {
            return ToolResult::error('الأقسام المتاحة للتصدير: '.implode('، ', array_keys($available)));
        }

        $report = $this->builder->build(
            $context->employee,
            $context->conversation,
            $this->filters($args, $context, 30),
            $context->canViewAll,
            $requested,
            isset($args['title']) ? (string) $args['title'] : null,
        );

        return new ToolResult(
            ['created' => true, 'report_id' => $report->id, 'title' => $report->title, 'sheets' => $report->params['sheets'] ?? null, 'note' => 'تم إنشاء ملف Excel وظهر للمستخدم زر التحميل. لا تكتب الرابط في ردك.'],
            ['type' => 'file', 'format' => 'xlsx', 'title' => $report->title, 'url' => $report->downloadUrl(), 'size' => $report->size, 'report_id' => $report->id],
        );
    }
}
