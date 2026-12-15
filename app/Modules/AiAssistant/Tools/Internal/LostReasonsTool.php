<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Modules\AiAssistant\Insights\BusinessInsights;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Modules\AiAssistant\Tools\ToolResult;

class LostReasonsTool extends InternalTool
{
    public function __construct(private readonly BusinessInsights $insights) {}

    public function name(): string
    {
        return 'analyze_lost_bookings';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'تحليل أسباب خسارة/رفض الطلبات في فترة: كل سبب وعدده ونسبته ومقارنته بالفترة السابقة، الرفض البنكي (سمة، الالتزامات، شروط التمويل)، التوزيع حسب المنصة والسيارة والموظف، ومقارنة متوسط القسط والدفعة الأولى بين المكسوب والمرفوض. استخدمها لأسئلة مثل "ليه الرفض كتير؟".',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => $this->periodParameters(),
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $analysis = $this->insights->lostReasons($this->filters($args, $context, 90), $context->canViewAll);

        return new ToolResult($analysis, [
            'type' => 'bars',
            'title' => 'أسباب الخسارة والرفض',
            'range' => $analysis['range'],
            'bars' => array_map(fn (array $r) => ['label' => $r['reason'], 'value' => $r['count'], 'highlight' => $r['is_bank_rejection']], $analysis['reasons']),
        ]);
    }
}
