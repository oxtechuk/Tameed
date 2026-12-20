<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Services;

use App\Models\Employee;
use App\Models\Lead;
use App\Modules\AiAssistant\Insights\BusinessInsights;
use App\Modules\AiAssistant\Models\AssistantConversation;
use App\Modules\AiAssistant\Tools\Internal\PipelineTool;
use App\Modules\AiAssistant\Tools\ToolContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * "سالم يقترح": what needs attention now, computed from the same data tools as the chat
 * (no model call, so it's instant and free). Each item carries the question to ask سالم about it.
 */
class SalemBriefing
{
    private const CACHE_SECONDS = 300;

    public function __construct(
        private readonly PipelineTool $pipeline,
        private readonly BusinessInsights $insights,
        private readonly AssistantSettings $settings,
    ) {}

    /**
     * @return list<array{key: string, tone: string, value: int|float|null, title: string, hint: string, prompt: string}>
     */
    public function for(Employee $employee, bool $canViewAll): array
    {
        return Cache::remember("salem.briefing.{$employee->id}.".($canViewAll ? 'all' : 'own'), self::CACHE_SECONDS, fn () => $this->build($employee, $canViewAll));
    }

    /**
     * @return list<array{key: string, tone: string, value: int|float|null, title: string, hint: string, prompt: string}>
     */
    private function build(Employee $employee, bool $canViewAll): array
    {
        $context = new ToolContext(new AssistantConversation, $this->settings, $employee, $canViewAll);
        $pipeline = $this->pipeline->handle([], $context)->data;
        $items = [];

        if (($pipeline['overdue_follow_ups'] ?? 0) > 0) {
            $items[] = [
                'key' => 'overdue_follow_ups',
                'tone' => 'danger',
                'value' => $pipeline['overdue_follow_ups'],
                'title' => 'متابعات متأخرة',
                'hint' => 'طلبات فات موعد متابعتها',
                'prompt' => 'مين المتابعات المتأخرة عندي؟ رتّبها حسب الأولوية وقولي أبدأ بمين.',
            ];
        }

        if (($pipeline['stale_without_contact_7_days'] ?? 0) > 0) {
            $items[] = [
                'key' => 'stale',
                'tone' => 'warning',
                'value' => $pipeline['stale_without_contact_7_days'],
                'title' => 'طلبات بدون تواصل',
                'hint' => 'مفتوحة ومحدش كلمها من 7 أيام',
                'prompt' => 'إيه الطلبات المفتوحة اللي محدش تواصل معاها من أسبوع؟ واقترح رسالة متابعة.',
            ];
        }

        if (($pipeline['overdue_tasks'] ?? 0) > 0) {
            $items[] = [
                'key' => 'overdue_tasks',
                'tone' => 'warning',
                'value' => $pipeline['overdue_tasks'],
                'title' => 'مهام متأخرة',
                'hint' => 'من أصل '.($pipeline['open_tasks'] ?? 0).' مهمة مفتوحة',
                'prompt' => 'إيه المهام المتأخرة عندي وإيه أهمها؟',
            ];
        }

        if ($canViewAll) {
            $unassigned = Lead::query()->whereNull('assigned_to')->where('created_at', '>=', now()->subDays(30))->count();
            if ($unassigned > 0) {
                $items[] = [
                    'key' => 'unassigned_leads',
                    'tone' => 'info',
                    'value' => $unassigned,
                    'title' => 'عملاء غير مسندين',
                    'hint' => 'آخر 30 يوم بدون موظف مسؤول',
                    'prompt' => 'عندي عملاء جدد غير مسندين لموظف، أوزعهم إزاي على الفريق؟',
                ];
            }
        }

        $to = CarbonImmutable::today();
        $current = $context->reportFilters($to->subDays(29), $to);
        $now = $this->insights->headline($current);
        $before = $this->insights->headline($current->previous());
        $rate = $now['win_rate_percent'];
        $previousRate = $before['win_rate_percent'];

        $items[] = [
            'key' => 'win_rate',
            'tone' => $rate !== null && $previousRate !== null && $rate < $previousRate ? 'warning' : 'success',
            'value' => $rate,
            'title' => 'نسبة الإغلاق (30 يوم)',
            'hint' => $rate === null
                ? 'لا توجد صفقات مغلقة بعد في الفترة'
                : ($previousRate === null ? "{$now['won']} مكسوبة من {$now['bookings']} طلب" : 'كانت '.$previousRate.'% في الفترة السابقة'),
            'prompt' => 'لخّص أدائي آخر 30 يوم مقارنة باللي قبله، وإيه أهم حاجة أحسّنها؟',
        ];

        return $items;
    }
}
