<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Services;

use App\Models\Employee;
use App\Modules\AiAssistant\Models\AssistantConversation;
use App\Modules\AiAssistant\Models\AssistantMessage;
use App\Modules\AiAssistant\Providers\ProviderFactory;
use App\Modules\AiAssistant\Tools\Internal\InternalToolRegistry;
use App\Modules\AiAssistant\Tools\ToolContext;

/**
 * سالم: the internal assistant of the admin and sales team (Claude or GPT, data tools).
 */
class InternalAssistant
{
    public function __construct(
        private readonly AssistantSettings $settings,
        private readonly ProviderFactory $providers,
        private readonly InternalToolRegistry $tools,
        private readonly InternalPromptBuilder $prompts,
        private readonly AssistantRunner $runner,
    ) {}

    /** Admin or "manage-reports": company-wide numbers. Everyone else only sees their own work. */
    public function canViewAll(Employee $employee): bool
    {
        return $employee->isAdmin() || $employee->checkPermissionTo('manage-reports', 'employee');
    }

    public function canUse(Employee $employee): bool
    {
        return (bool) $this->settings->get('internal.enabled')
            && ($this->canViewAll($employee) || (bool) $this->settings->get('internal.allow_sales'));
    }

    public function repliesToday(Employee $employee): int
    {
        return AssistantMessage::query()
            ->where('role', AssistantMessage::ROLE_MODEL)
            ->whereNotNull('content')
            ->where('created_at', '>=', today())
            ->whereIn('conversation_id', AssistantConversation::query()->internal()->where('employee_id', $employee->id)->select('id'))
            ->count();
    }

    public function dailyLimitReached(Employee $employee): bool
    {
        return $this->repliesToday($employee) >= max(1, (int) $this->settings->get('internal.daily_messages_per_employee', 100));
    }

    /**
     * @return array{reply: string, cards: list<array<string, mixed>>, flags: list<string>, message_id: int}
     */
    public function reply(Employee $employee, AssistantConversation $conversation, string $message): array
    {
        $canViewAll = $this->canViewAll($employee);
        $provider = (string) $this->settings->get('internal.provider', 'anthropic');

        if ($conversation->title === null) {
            $conversation->forceFill(['title' => mb_substr(trim(preg_replace('/\s+/u', ' ', $message) ?? $message), 0, 80)])->save();
        }

        $profile = new AssistantProfile(
            provider: $this->providers->make($provider, $this->settings->internalProviderKey()),
            system: $this->prompts->build($employee, $canViewAll),
            declarations: $this->tools->declarations(),
            findTool: fn (string $name) => $this->tools->find($name),
            context: new ToolContext($conversation, $this->settings, $employee, $canViewAll),
            options: [
                'model' => (string) $this->settings->get('internal.model'),
                'effort' => (string) $this->settings->get('internal.effort', 'medium'),
                'max_output_tokens' => (int) $this->settings->get('internal.max_output_tokens', 8000),
            ],
            maxRounds: (int) $this->settings->get('internal.max_tool_rounds', 6),
            historyWindow: (int) $this->settings->get('internal.history_window', 30),
            emptyReply: 'ممكن توضّح سؤالك أكثر؟ مثلاً: أداء الشهر، أسباب الرفض، أو توقع الإيراد.',
            unavailableReply: 'سالم غير متاح حالياً (تعذّر الاتصال بمزوّد الذكاء الاصطناعي). حاول بعد قليل.',
        );

        return $this->runner->run($conversation, $message, $profile);
    }
}
