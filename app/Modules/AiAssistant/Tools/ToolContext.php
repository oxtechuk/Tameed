<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools;

use App\Models\Employee;
use App\Modules\AiAssistant\Models\AssistantConversation;
use App\Modules\AiAssistant\Services\AssistantSettings;
use App\Services\Reports\ReportFilters;
use Carbon\CarbonImmutable;

final class ToolContext
{
    /**
     * @param  Employee|null  $employee  the employee talking to the internal assistant (null for customers)
     * @param  bool  $canViewAll  admin or "manage-reports"; otherwise data tools only see the employee's own work
     */
    public function __construct(
        public readonly AssistantConversation $conversation,
        public readonly AssistantSettings $settings,
        public readonly ?Employee $employee = null,
        public readonly bool $canViewAll = false,
    ) {}

    public function showPrices(): bool
    {
        return (bool) $this->settings->get('show_prices', true);
    }

    public function maxResults(): int
    {
        return max(1, min(8, (int) $this->settings->get('max_results', 4)));
    }

    /**
     * Report filters for a data tool, with the same visibility rule as the reports page:
     * without full access an employee only ever sees their own bookings and leads.
     */
    public function reportFilters(CarbonImmutable $from, CarbonImmutable $to, ?int $employeeId = null, ?int $brandId = null): ReportFilters
    {
        return new ReportFilters(
            $from->startOfDay(),
            $to->endOfDay(),
            $this->canViewAll ? $employeeId : $this->employee?->id,
            $brandId,
            ! $this->canViewAll,
        );
    }
}
