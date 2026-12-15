<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Modules\AiAssistant\Insights\BusinessInsights;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Modules\AiAssistant\Tools\ToolResult;
use Carbon\CarbonImmutable;

/**
 * Enterprise: statistical forecast of revenue, sales or demand for the coming months.
 */
class ForecastTool extends InternalTool
{
    public function __construct(private readonly BusinessInsights $insights) {}

    public function enterpriseOnly(): bool
    {
        return true;
    }

    public function name(): string
    {
        return 'forecast_business';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'توقع إحصائي للأشهر القادمة من بيانات الموقع: revenue (الإيراد = صافي العمولة)، sales_value (قيمة المبيعات)، won (عدد الصفقات المكسوبة)، bookings (الطلبات)، leads (العملاء المحتملين). يرجع التاريخ الشهري والتوقع مع نطاق أدنى/أعلى ودرجة الثقة. الأرقام محسوبة، فاعرضها كما هي.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'metric' => ['type' => 'STRING', 'description' => 'revenue | sales_value | won | bookings | leads'],
                    'months_ahead' => ['type' => 'INTEGER', 'description' => 'عدد الأشهر القادمة (1-12، الافتراضي 3).'],
                    'history_months' => ['type' => 'INTEGER', 'description' => 'عدد الأشهر السابقة المستخدمة (6-36، الافتراضي 24).'],
                    'employee_id' => ['type' => 'INTEGER', 'description' => 'رقم موظف (للإدارة فقط).'],
                    'brand_id' => ['type' => 'INTEGER', 'description' => 'رقم ماركة (اختياري).'],
                ],
                'required' => ['metric'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $metric = (string) ($args['metric'] ?? 'revenue');
        if (! array_key_exists($metric, BusinessInsights::METRICS)) {
            return ToolResult::error('المقياس غير معروف. المتاح: '.implode('، ', array_keys(BusinessInsights::METRICS)));
        }

        $scope = $context->reportFilters(
            CarbonImmutable::today(),
            CarbonImmutable::today(),
            isset($args['employee_id']) ? (int) $args['employee_id'] ?: null : null,
            isset($args['brand_id']) ? (int) $args['brand_id'] ?: null : null,
        );

        $forecast = $this->insights->forecast(
            $metric,
            max(1, min(12, (int) ($args['months_ahead'] ?? 3))),
            max(6, min(36, (int) ($args['history_months'] ?? 24))),
            $scope,
        );
        $forecast['scope'] = $context->canViewAll ? 'company' : 'own_work_only';

        return new ToolResult($forecast, [
            'type' => 'forecast',
            'title' => 'توقع: '.$forecast['metric_label'],
            'is_money' => $forecast['is_money'],
            'confidence' => $forecast['confidence'],
            'history' => array_slice($forecast['history'], -12),
            'forecast' => $forecast['forecast'],
        ]);
    }
}
