<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Modules\AiAssistant\Insights\BusinessInsights;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Modules\AiAssistant\Tools\ToolResult;

class CampaignPerformanceTool extends InternalTool
{
    public function __construct(private readonly BusinessInsights $insights) {}

    public function name(): string
    {
        return 'campaign_performance';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'أداء الحملات الإعلانية (utm_campaign) فعلياً: العملاء، الطلبات، المكسوب، الخسران، نسبة الإغلاق، العمولة، أول وآخر ظهور، مع متوسطات المقارنة. ابحث بجزء من اسم الحملة أو اتركه فارغاً لأعلى الحملات.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'campaign' => ['type' => 'STRING', 'description' => 'جزء من اسم الحملة (اختياري).'],
                    'limit' => ['type' => 'INTEGER', 'description' => 'عدد الحملات (الافتراضي 15، الأقصى 50).'],
                    ...$this->periodParameters(),
                ],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $search = trim((string) ($args['campaign'] ?? ''));
        $filters = $this->filters($args, $context, 180);
        $result = $this->insights->campaigns($filters, $search !== '' ? $search : null, (int) ($args['limit'] ?? 15));

        return new ToolResult([
            'range' => ['from' => $filters->from->toDateString(), 'to' => $filters->to->toDateString()],
            ...$result,
            'note' => $result['campaigns'] === [] ? 'لا توجد طلبات مرتبطة بحملة بهذا الاسم في الفترة.' : null,
        ]);
    }
}
