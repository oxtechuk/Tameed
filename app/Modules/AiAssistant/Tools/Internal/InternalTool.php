<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Modules\AiAssistant\Tools\AssistantTool;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Services\Reports\ReportFilters;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Base of the internal assistant's (سالم) read-only data tools.
 */
abstract class InternalTool implements AssistantTool
{
    /** Enterprise-only tools are hidden on the standard edition. */
    public function enterpriseOnly(): bool
    {
        return false;
    }

    /**
     * Shared "from / to / period_days" parameters.
     *
     * @return array<string, array<string, string>>
     */
    protected function periodParameters(): array
    {
        return [
            'from' => ['type' => 'STRING', 'description' => 'بداية الفترة YYYY-MM-DD (اختياري).'],
            'to' => ['type' => 'STRING', 'description' => 'نهاية الفترة YYYY-MM-DD (اختياري، الافتراضي اليوم).'],
            'period_days' => ['type' => 'INTEGER', 'description' => 'بديل عن from: عدد الأيام الأخيرة (مثلاً 30 أو 90).'],
            'employee_id' => ['type' => 'INTEGER', 'description' => 'رقم موظف لتصفية أرقامه فقط (للإدارة فقط).'],
            'brand_id' => ['type' => 'INTEGER', 'description' => 'رقم ماركة للتصفية (اختياري).'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     */
    protected function filters(array $args, ToolContext $context, int $defaultDays = 30): ReportFilters
    {
        $to = $this->date($args['to'] ?? null) ?? CarbonImmutable::today();
        $from = $this->date($args['from'] ?? null)
            ?? $to->subDays(max(1, min(1095, (int) ($args['period_days'] ?? $defaultDays))) - 1);

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        return $context->reportFilters(
            $from,
            $to,
            isset($args['employee_id']) ? (int) $args['employee_id'] ?: null : null,
            isset($args['brand_id']) ? (int) $args['brand_id'] ?: null : null,
        );
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
