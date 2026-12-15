<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Models\Booking;
use App\Models\Task;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Modules\AiAssistant\Tools\ToolResult;
use App\Services\Reports\ReportMetrics;
use Carbon\CarbonImmutable;

/**
 * What needs attention right now: open bookings by stage, overdue follow-ups, stale deals, tasks.
 */
class PipelineTool extends InternalTool
{
    private const STALE_DAYS = 7;

    public function name(): string
    {
        return 'pipeline_snapshot';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'الوضع الحالي (الآن): الطلبات المفتوحة حسب المرحلة، المتابعات المتأخرة، الصفقات الراكدة بدون تواصل، والمهام المتأخرة. مناسبة لأسئلة "إيه المطلوب مني النهارده؟" أو "فين الطلبات واقفة؟".',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'employee_id' => ['type' => 'INTEGER', 'description' => 'رقم موظف (للإدارة فقط).'],
                ],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $filters = $context->reportFilters(CarbonImmutable::today(), CarbonImmutable::today(), isset($args['employee_id']) ? (int) $args['employee_id'] : null);
        $closed = [...ReportMetrics::wonStatuses(), ...ReportMetrics::lostStatuses()];
        $open = fn () => $filters->bookingsNow()->whereNotIn('bookings.status', $closed);

        $byStatus = $open()->toBase()->selectRaw('bookings.status as status, count(*) as total')->groupBy('bookings.status')->pluck('total', 'status');

        $stages = $byStatus->map(fn ($total, $status) => [
            'status' => Booking::STATUSES[$status]['label'] ?? $status,
            'count' => (int) $total,
        ])->sortByDesc('count')->values()->all();

        $staleBefore = now()->subDays(self::STALE_DAYS);
        $tasks = Task::query()
            ->where('status', '!=', 'done')
            ->when(! $context->canViewAll || isset($args['employee_id']), fn ($q) => $q->where('assigned_to', $filters->employeeId))
            ->toBase()
            ->selectRaw('count(*) as open, sum(case when due_date is not null and due_date < ? then 1 else 0 end) as overdue', [today()->toDateString()])
            ->first();

        $oldestOverdue = $open()->whereNotNull('bookings.follow_up_at')->where('bookings.follow_up_at', '<', now())
            ->with('car:id,name')
            ->orderBy('bookings.follow_up_at')
            ->limit(5)
            ->get(['bookings.id', 'bookings.client_name', 'bookings.status', 'bookings.follow_up_at', 'bookings.car_id'])
            ->map(fn (Booking $booking) => [
                'booking_id' => $booking->id,
                'client' => $booking->client_name,
                'status' => Booking::STATUSES[$booking->status]['label'] ?? $booking->status,
                'car' => $booking->car?->getTranslation('name', 'ar', false),
                'follow_up_was_due' => $booking->follow_up_at?->toDateString(),
            ])->all();

        return new ToolResult([
            'scope' => $context->canViewAll && ! isset($args['employee_id']) ? 'company' : 'own_work_only',
            'open_bookings' => array_sum(array_column($stages, 'count')),
            'by_stage' => $stages,
            'overdue_follow_ups' => $open()->whereNotNull('bookings.follow_up_at')->where('bookings.follow_up_at', '<', now())->count(),
            'stale_without_contact_7_days' => $open()
                ->where(fn ($q) => $q->where('bookings.last_contacted_at', '<', $staleBefore)
                    ->orWhere(fn ($q) => $q->whereNull('bookings.last_contacted_at')->where('bookings.created_at', '<', $staleBefore)))
                ->count(),
            'oldest_overdue_follow_ups' => $oldestOverdue,
            'open_tasks' => (int) ($tasks->open ?? 0),
            'overdue_tasks' => (int) ($tasks->overdue ?? 0),
        ]);
    }
}
