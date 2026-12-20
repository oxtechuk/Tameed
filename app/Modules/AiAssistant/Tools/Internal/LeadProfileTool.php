<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Models\Booking;
use App\Models\Employee;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\Task;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Modules\AiAssistant\Tools\ToolResult;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * One lead's file: contact, status, owner, notes, finance requests and open tasks.
 * Visibility follows LeadPolicy: admins see every lead, others only the leads assigned to them.
 */
class LeadProfileTool extends InternalTool
{
    private const MAX_MATCHES = 6;

    private const MAX_NOTES = 10;

    private const MAX_BOOKINGS = 10;

    public function name(): string
    {
        return 'lead_profile';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'ملف عميل واحد من الـ CRM: بياناته، حالته، المسؤول عنه، مصدره، الملاحظات الداخلية، طلبات التمويل وحالاتها، المتابعات والمهام المفتوحة. استخدمها لأي سؤال عن عميل بعينه ("لخّص وضع العميل"، "إيه آخر حاجة حصلت مع فلان؟"، "أعمل إيه مع العميل ده؟"). ابحث برقم العميل lead_id إن وُجد، وإلا بالاسم أو الجوال في query. إذا رجعت أكثر من نتيجة اسأل الموظف أيهم يقصد.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'lead_id' => ['type' => 'INTEGER', 'description' => 'رقم العميل (#id) إن كان معروفاً.'],
                    'query' => ['type' => 'STRING', 'description' => 'اسم العميل أو رقم جواله (بديل عن lead_id).'],
                ],
            ],
        ];
    }

    public function handle(array $args, ToolContext $context): ToolResult
    {
        $employee = $context->employee;
        if (! $employee || Gate::forUser($employee)->denies('viewAny', Lead::class)) {
            return ToolResult::error('لا تملك صلاحية الاطلاع على ملفات العملاء.');
        }

        $leadId = (int) ($args['lead_id'] ?? 0);
        $search = trim((string) ($args['query'] ?? ''));

        if ($leadId > 0) {
            $lead = $this->visibleLeads($employee)->find($leadId);

            return $lead
                ? $this->profile($lead, $employee)
                : ToolResult::error('العميل غير موجود أو غير مسند إليك.');
        }

        if ($search === '') {
            return ToolResult::error('حدّد رقم العميل أو اسمه أو جواله.');
        }

        $matches = $this->search($this->visibleLeads($employee), $search);

        if ($matches->isEmpty()) {
            return ToolResult::error("لا يوجد عميل مطابق لـ \"{$search}\" ضمن العملاء المتاحين لك.");
        }

        if ($matches->count() > 1) {
            return new ToolResult([
                'multiple_matches' => true,
                'instruction' => 'اعرض الخيارات واسأل الموظف أيهم يقصد، ثم استدعِ الأداة برقم العميل.',
                'matches' => $matches->map(fn (Lead $lead) => [
                    'lead_id' => $lead->id,
                    'name' => $lead->client_name,
                    'phone' => $lead->client_phone,
                    'status' => $lead->status_label,
                    'assigned_to' => $lead->assignedTo?->name,
                    'created_at' => $lead->created_at?->toDateString(),
                ])->all(),
            ]);
        }

        return $this->profile($matches->first(), $employee);
    }

    /**
     * @return Builder<Lead>
     */
    private function visibleLeads(Employee $employee): Builder
    {
        return Lead::query()->when(! $employee->isAdmin(), fn (Builder $q) => $q->where('assigned_to', $employee->id));
    }

    /**
     * @param  Builder<Lead>  $leads
     * @return Collection<int, Lead>
     */
    private function search(Builder $leads, string $search): Collection
    {
        $digits = preg_replace('/\D/', '', strtr($search, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']));

        // Phones are stored as 9665xxxxxxxx: match on the last 9 digits, whatever format was typed.
        $query = strlen($digits) >= 7
            ? $leads->where('client_phone', 'like', '%'.substr($digits, -9).'%')
            : $leads->where('client_name', 'like', '%'.$search.'%');

        return $query->with('assignedTo:id,name')->latest('id')->limit(self::MAX_MATCHES)->get();
    }

    private function profile(Lead $lead, Employee $employee): ToolResult
    {
        $lead->loadMissing(['assignedTo:id,name', 'contactSource:id,name', 'car']);

        $bookings = $lead->client_phone
            ? Booking::query()
                ->with('car')
                ->where('client_phone', $lead->client_phone)
                ->when(! $employee->isAdmin(), fn (Builder $q) => $q->where('assigned_to', $employee->id))
                ->latest('id')
                ->limit(self::MAX_BOOKINGS)
                ->get()
            : collect();

        $tasks = $bookings->isEmpty() ? collect() : Task::query()
            ->whereIn('booking_id', $bookings->pluck('id'))
            ->where('status', '!=', 'done')
            ->orderBy('due_date')
            ->get();

        $notes = LeadNote::query()->with('employee:id,name')->where('lead_id', $lead->id)->latest('id')->limit(self::MAX_NOTES)->get();

        $lastContact = $bookings->pluck('last_contacted_at')->filter()->max();
        $nextFollowUp = $bookings->pluck('follow_up_at')->filter()->min();
        $today = today();

        return new ToolResult([
            'lead' => [
                'lead_id' => $lead->id,
                'name' => $lead->client_name,
                'phone' => $lead->client_phone,
                'email' => $lead->client_email,
                'status' => $lead->status_label,
                'status_details' => $lead->status_details,
                'source' => $lead->contactSource?->name,
                'marketing_channel' => $lead->marketing_channel,
                'utm_campaign' => $lead->utm_campaign,
                'interested_car' => $lead->car?->name,
                'assigned_to' => $lead->assignedTo?->name ?? 'غير مسند',
                'started_at' => $lead->started_at?->toDateString(),
                'created_at' => $lead->created_at?->toDateString(),
                'days_since_created' => $lead->created_at ? (int) $lead->created_at->diffInDays(now()) : null,
            ],
            'follow_up' => [
                'last_contacted_at' => $this->date($lastContact),
                'days_since_last_contact' => $lastContact ? (int) $lastContact->diffInDays(now()) : null,
                'next_follow_up_at' => $this->date($nextFollowUp),
                'follow_up_overdue' => $nextFollowUp !== null && $nextFollowUp->lt($today),
            ],
            'bookings_scope' => $employee->isAdmin() ? 'all' : 'assigned_to_you_only',
            'bookings' => $bookings->map(fn (Booking $booking) => [
                'booking_id' => $booking->id,
                'status' => $booking->status_label,
                'status_group' => Booking::STATUSES[$booking->status]['group'] ?? null,
                'pending_reason' => $booking->pending_reason,
                'car' => $booking->car?->name,
                'type' => Booking::BOOKING_TYPES_LABELS[$booking->booking_type] ?? $booking->booking_type,
                'total_price' => $booking->total_price !== null ? (float) $booking->total_price : null,
                'down_payment' => $booking->down_payment !== null ? (float) $booking->down_payment : null,
                'monthly_installment' => $booking->monthly_installment !== null ? (float) $booking->monthly_installment : null,
                'duration_years' => $booking->duration_years,
                'created_at' => $booking->created_at?->toDateString(),
                'last_contacted_at' => $this->date($booking->last_contacted_at),
                'follow_up_at' => $this->date($booking->follow_up_at),
            ])->all(),
            'open_tasks' => $tasks->map(fn (Task $task) => [
                'title' => $task->title,
                'priority' => $task->priority,
                'due_date' => $task->due_date ? substr((string) $task->due_date, 0, 10) : null,
                'overdue' => $task->due_date !== null && substr((string) $task->due_date, 0, 10) < $today->toDateString(),
            ])->all(),
            'notes' => $notes->map(fn (LeadNote $note) => [
                'body' => mb_substr($note->body, 0, 500),
                'by' => $note->employee?->name ?? 'النظام',
                'source' => $note->source,
                'at' => $note->created_at?->toDateTimeString(),
            ])->all(),
        ], [
            'type' => 'lead',
            'lead_id' => $lead->id,
            'name' => $lead->client_name,
            'phone' => $lead->client_phone,
            'status' => $lead->status_label,
            'status_key' => $lead->status,
            'assigned_to' => $lead->assignedTo?->name,
            'bookings' => $bookings->count(),
            'open_tasks' => $tasks->count(),
            'last_contacted_at' => $this->date($lastContact),
        ]);
    }

    private function date(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toDateString() : null;
    }
}
