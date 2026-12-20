<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Modules\AiAssistant\Insights\PdfReportBuilder;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Modules\AiAssistant\Tools\ToolResult;

/**
 * Enterprise: a downloadable PDF of the period, forecasts, lost reasons and campaigns.
 */
class GeneratePdfReportTool extends InternalTool
{
    public function __construct(private readonly PdfReportBuilder $builder) {}

    public function enterpriseOnly(): bool
    {
        return true;
    }

    public function name(): string
    {
        return 'generate_pdf_report';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'ينشئ ملف PDF عربي قابل للتحميل: ملخص الفترة مقارنة بالسابقة، توقع الإيراد والصفقات والطلبات للأشهر القادمة، و(في business_review) أسباب الخسارة وأداء الحملات. استدعِها فقط إذا طلب المستخدم ملف/PDF/تقرير للتحميل. يفضّل أن تحلل البيانات أولاً بالأدوات الأخرى ثم تكتب خلاصتك في analyst_notes.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'kind' => ['type' => 'STRING', 'description' => 'forecast (توقعات وإيرادات) | business_review (مراجعة شاملة مع أسباب الرفض والحملات)'],
                    'months_ahead' => ['type' => 'INTEGER', 'description' => 'أشهر التوقع (1-12، الافتراضي 3).'],
                    'title' => ['type' => 'STRING', 'description' => 'عنوان التقرير (اختياري).'],
                    'analyst_notes' => ['type' => 'STRING', 'description' => 'خلاصتك وتوصياتك بالعربي (فقرات قصيرة)، مبنية فقط على أرقام حصلت عليها من الأدوات.'],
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

        $report = $this->builder->build(
            $context->employee,
            $context->conversation,
            $this->filters($args, $context, 90),
            (string) ($args['kind'] ?? 'forecast'),
            max(1, min(12, (int) ($args['months_ahead'] ?? 3))),
            isset($args['title']) ? (string) $args['title'] : null,
            isset($args['analyst_notes']) ? mb_substr((string) $args['analyst_notes'], 0, 4000) : null,
        );

        return new ToolResult(
            ['created' => true, 'report_id' => $report->id, 'title' => $report->title, 'note' => 'تم إنشاء الملف وظهر للمستخدم زر التحميل. لا تكتب الرابط في ردك.'],
            ['type' => 'file', 'format' => 'pdf', 'title' => $report->title, 'url' => $report->downloadUrl(), 'size' => $report->size, 'report_id' => $report->id],
        );
    }
}
