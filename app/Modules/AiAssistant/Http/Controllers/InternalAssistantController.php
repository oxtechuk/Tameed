<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Http\Controllers;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Models\Employee;
use App\Modules\AiAssistant\Insights\ExcelReportBuilder;
use App\Modules\AiAssistant\Insights\PdfReportBuilder;
use App\Modules\AiAssistant\Models\AssistantConversation;
use App\Modules\AiAssistant\Models\AssistantMessage;
use App\Modules\AiAssistant\Models\AssistantReport;
use App\Modules\AiAssistant\Services\AssistantSettings;
use App\Modules\AiAssistant\Services\InternalAssistant;
use App\Modules\AiAssistant\Services\SalemBriefing;
use App\Modules\AiAssistant\Tools\ToolContext;
use App\Services\Edition;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * سالم for employees: chat, own conversation history, daily suggestions, Excel exports (all editions)
 * and PDF reports (enterprise). Conversations and files are private to the employee who created them.
 */
class InternalAssistantController extends ApiBaseController
{
    public function config(Request $request, AssistantSettings $settings, InternalAssistant $assistant, ExcelReportBuilder $excel): ApiResponse
    {
        $employee = $this->employee($request);
        $canUse = $assistant->canUse($employee);
        $enterprise = Edition::isEnterprise();

        return $this->respondSuccess([
            'name' => AssistantSettings::INTERNAL_NAME,
            'available' => $canUse,
            'ready' => $canUse && $settings->isInternalReady(),
            'is_admin' => $employee->isAdmin(),
            'enterprise' => $enterprise,
            'can_view_all' => $assistant->canViewAll($employee),
            'provider' => AssistantSettings::INTERNAL_PROVIDERS[$settings->get('internal.provider')]['label'] ?? null,
            'replies_today' => $canUse ? $assistant->repliesToday($employee) : 0,
            'daily_limit' => (int) $settings->get('internal.daily_messages_per_employee'),
            'report_kinds' => $enterprise ? PdfReportBuilder::KINDS : [],
            'export_sections' => $canUse ? $excel->availableSections($employee, $assistant->canViewAll($employee)) : [],
            'suggestions' => array_values(array_filter([
                'إيه المطلوب مني النهارده؟',
                'لخّص أداء آخر 30 يوم مقارنة باللي قبله',
                'ليه الطلبات المرفوضة كتير الشهر ده؟',
                'أنهي حملة إعلانية جابت أحسن نتيجة؟',
                $enterprise ? 'توقع الإيراد للـ 3 شهور الجاية' : null,
                $enterprise ? 'تتوقع حملة "رمضان-سناب" تنجح؟' : null,
                $enterprise ? 'اعملي تقرير PDF بالتوقعات والإيرادات' : null,
            ])),
        ]);
    }

    public function chat(Request $request, AssistantSettings $settings, InternalAssistant $assistant): ApiResponse
    {
        $employee = $this->employee($request);
        $validated = $request->validate([
            'session_id' => ['nullable', 'uuid'],
            'message' => ['required', 'string', 'max:4000'],
        ]);

        if (! $assistant->canUse($employee)) {
            return $this->respondError('سالم غير متاح لحسابك.', 403);
        }
        if (! $settings->isInternalReady()) {
            return $this->respondError('سالم غير مفعّل بعد: اختر Gemini (بنفس مفتاح مساعد العملاء) أو أضف مفتاح Claude أو OpenAI من إعدادات المساعد.', 422);
        }
        if ($assistant->dailyLimitReached($employee)) {
            return $this->respondError('وصلت للحد اليومي من الرسائل مع سالم. يتجدد غداً.', 429);
        }

        $conversation = $this->ownConversation($employee, $validated['session_id'] ?? null, true);
        $result = $assistant->reply($employee, $conversation, trim((string) $validated['message']));

        return $this->respondSuccess([
            'session_id' => $conversation->session_id,
            'title' => $conversation->title,
            'reply' => $result['reply'],
            'cards' => $result['cards'],
            'message_id' => $result['message_id'],
        ]);
    }

    public function conversations(Request $request): ApiResponse
    {
        $employee = $this->employee($request);

        $conversations = AssistantConversation::query()->internal()
            ->where('employee_id', $employee->id)
            ->latest('last_activity_at')
            ->limit(50)
            ->get(['session_id', 'title', 'messages_count', 'last_activity_at', 'created_at']);

        return $this->respondSuccess($conversations);
    }

    public function conversation(Request $request, string $sessionId): ApiResponse
    {
        $conversation = $this->ownConversation($this->employee($request), $sessionId, false);

        return $this->respondSuccess([
            'session_id' => $conversation->session_id,
            'title' => $conversation->title,
            'messages' => $conversation->messages()
                ->whereIn('role', [AssistantMessage::ROLE_USER, AssistantMessage::ROLE_MODEL])
                ->whereNotNull('content')
                ->get()
                ->map(fn (AssistantMessage $message) => [
                    'id' => $message->id,
                    'role' => $message->role,
                    'content' => $message->content,
                    'cards' => $message->cards ?? [],
                    'created_at' => $message->created_at?->toIso8601String(),
                ]),
        ]);
    }

    public function destroyConversation(Request $request, string $sessionId): ApiResponse
    {
        $this->ownConversation($this->employee($request), $sessionId, false)->delete();

        return $this->respondDeleted('تم حذف المحادثة');
    }

    public function reports(Request $request): ApiResponse
    {
        $employee = $this->employee($request);

        $reports = AssistantReport::query()
            ->when(! $employee->isAdmin(), fn ($q) => $q->where('employee_id', $employee->id))
            ->with('employee:id,name')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (AssistantReport $report) => [
                'id' => $report->id,
                'title' => $report->title,
                'kind' => $report->kind,
                'format' => $report->format(),
                'params' => $report->params,
                'size' => $report->size,
                'employee' => $report->employee?->name,
                'url' => $report->downloadUrl(),
                'created_at' => $report->created_at?->toIso8601String(),
            ]);

        return $this->respondSuccess($reports);
    }

    /**
     * One-click PDF from the reports tab (no model call, enterprise only).
     */
    public function createReport(Request $request, InternalAssistant $assistant, AssistantSettings $settings, PdfReportBuilder $builder): ApiResponse
    {
        $employee = $this->employee($request);
        if (! Edition::isEnterprise()) {
            return $this->respondError('تقارير PDF متاحة في نسخة Enterprise فقط.', 403);
        }
        if (! $assistant->canUse($employee)) {
            return $this->respondError('سالم غير متاح لحسابك.', 403);
        }

        $validated = $request->validate([
            'kind' => ['required', Rule::in(array_keys(PdfReportBuilder::KINDS))],
            'months_ahead' => ['nullable', 'integer', 'between:1,12'],
            'period_days' => ['nullable', 'integer', 'between:7,1095'],
            'title' => ['nullable', 'string', 'max:150'],
        ]);

        $context = new ToolContext(new AssistantConversation, $settings, $employee, $assistant->canViewAll($employee));
        $to = CarbonImmutable::today();
        $report = $builder->build(
            $employee,
            null,
            $context->reportFilters($to->subDays((int) ($validated['period_days'] ?? 90) - 1), $to),
            $validated['kind'],
            (int) ($validated['months_ahead'] ?? 3),
            $validated['title'] ?? null,
        );

        return $this->respondCreated(['id' => $report->id, 'title' => $report->title, 'format' => $report->format(), 'url' => $report->downloadUrl(), 'size' => $report->size], 'تم إنشاء التقرير');
    }

    /**
     * Excel workbook of report sections and/or the leads list (every edition, every employee who may use سالم).
     */
    public function createExport(Request $request, InternalAssistant $assistant, AssistantSettings $settings, ExcelReportBuilder $builder): ApiResponse
    {
        $employee = $this->employee($request);
        if (! $assistant->canUse($employee)) {
            return $this->respondError('سالم غير متاح لحسابك.', 403);
        }

        $canViewAll = $assistant->canViewAll($employee);
        $validated = $request->validate([
            'sections' => ['required', 'array', 'min:1', 'max:12'],
            'sections.*' => ['string', Rule::in(array_keys($builder->availableSections($employee, $canViewAll)))],
            'period_days' => ['nullable', 'integer', 'between:1,1095'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'title' => ['nullable', 'string', 'max:150'],
        ]);

        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to']) : CarbonImmutable::today();
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from']) : $to->subDays((int) ($validated['period_days'] ?? 30) - 1);

        $context = new ToolContext(new AssistantConversation, $settings, $employee, $canViewAll);
        $report = $builder->build($employee, null, $context->reportFilters($from, $to), $canViewAll, $validated['sections'], $validated['title'] ?? null);

        return $this->respondCreated(['id' => $report->id, 'title' => $report->title, 'format' => $report->format(), 'url' => $report->downloadUrl(), 'size' => $report->size], 'تم إنشاء ملف Excel');
    }

    /**
     * "سالم يقترح": what needs attention now (no model call).
     */
    public function briefing(Request $request, InternalAssistant $assistant, SalemBriefing $briefing): ApiResponse
    {
        $employee = $this->employee($request);
        if (! $assistant->canUse($employee)) {
            return $this->respondError('سالم غير متاح لحسابك.', 403);
        }

        return $this->respondSuccess($briefing->for($employee, $assistant->canViewAll($employee)));
    }

    public function download(Request $request, AssistantReport $report): StreamedResponse
    {
        $employee = $this->employee($request);
        if ($report->employee_id !== $employee->id && ! $employee->isAdmin()) {
            abort(404);
        }
        if (! Storage::disk('local')->exists($report->path)) {
            abort(404, 'الملف لم يعد موجوداً.');
        }

        return Storage::disk('local')->download($report->path, $report->downloadName(), [
            'Content-Type' => $report->mimeType(),
        ]);
    }

    private function ownConversation(Employee $employee, ?string $sessionId, bool $create): AssistantConversation
    {
        $existing = $sessionId
            ? AssistantConversation::query()->internal()->where('session_id', $sessionId)->where('employee_id', $employee->id)->first()
            : null;

        if ($existing) {
            return $existing;
        }
        if (! $create) {
            abort(404);
        }

        return AssistantConversation::create([
            'session_id' => (string) Str::uuid(),
            'channel' => 'internal',
            'audience' => AssistantConversation::AUDIENCE_INTERNAL,
            'employee_id' => $employee->id,
            'locale' => app()->getLocale(),
        ]);
    }

    private function employee(Request $request): Employee
    {
        /** @var Employee|null $employee */
        $employee = $request->user('employee');
        if (! $employee) {
            abort(401);
        }

        return $employee;
    }
}
