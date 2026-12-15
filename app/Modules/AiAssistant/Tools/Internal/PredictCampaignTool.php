<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Modules\AiAssistant\Insights\BusinessInsights;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Modules\AiAssistant\Tools\ToolResult;

/**
 * Enterprise: will a campaign (by name, optionally platform) likely succeed? Based on similar past campaigns.
 */
class PredictCampaignTool extends InternalTool
{
    public function __construct(private readonly BusinessInsights $insights) {}

    public function enterpriseOnly(): bool
    {
        return true;
    }

    public function name(): string
    {
        return 'predict_campaign';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'توقع نجاح أو ضعف حملة إعلانية باسمها (جديدة أو شغالة) بناءً على أداء الحملات السابقة المشابهة بالاسم والمنصة: احتمال النجاح، نسبة الإغلاق المتوقعة، الطلبات والعمولة المتوقعة، ودرجة الثقة. اشرح الأسباب من البيانات المرجعة واقترح تحسينات.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'campaign_name' => ['type' => 'STRING', 'description' => 'اسم الحملة كما سيُكتب في utm_campaign أو قريباً منه.'],
                    'channel' => ['type' => 'STRING', 'description' => 'المنصة إن عُرفت: Meta, Snapchat, TikTok, Google Ads, X...'],
                    'period_days' => ['type' => 'INTEGER', 'description' => 'فترة التاريخ المستخدم (الافتراضي 365 يوم).'],
                ],
                'required' => ['campaign_name'],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $name = trim((string) ($args['campaign_name'] ?? ''));
        if ($name === '') {
            return ToolResult::error('اكتب اسم الحملة.');
        }

        $channel = trim((string) ($args['channel'] ?? ''));
        $prediction = $this->insights->predictCampaign($name, $channel !== '' ? $channel : null, $this->filters($args, $context, 365));

        return new ToolResult($prediction, isset($prediction['success_probability_percent']) ? [
            'type' => 'campaign_outlook',
            'campaign' => $name,
            'verdict' => $prediction['verdict'],
            'probability' => $prediction['success_probability_percent'],
            'confidence' => $prediction['confidence'],
            'expected_win_rate' => $prediction['expected_win_rate_percent'],
        ] : null);
    }
}
