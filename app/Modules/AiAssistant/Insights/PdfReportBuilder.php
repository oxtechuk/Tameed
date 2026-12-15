<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Insights;

use App\Models\Employee;
use App\Modules\AiAssistant\Models\AssistantConversation;
use App\Modules\AiAssistant\Models\AssistantReport;
use App\Services\Api\Store\SettingApiService;
use App\Services\Reports\ReportFilters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use Throwable;

/**
 * Enterprise: renders the "business outlook" PDF (period summary, forecasts, lost reasons,
 * campaigns, the assistant's notes) with mpdf (Arabic shaping + RTL) on the private disk.
 */
class PdfReportBuilder
{
    public const KINDS = [
        'forecast' => 'تقرير التوقعات والإيرادات',
        'business_review' => 'تقرير مراجعة الأداء والتوقعات',
    ];

    public function __construct(
        private readonly BusinessInsights $insights,
        private readonly SettingApiService $settingApi,
    ) {}

    /**
     * @param  ReportFilters  $period  the reviewed period, already scoped to what the employee may see
     */
    public function build(
        Employee $employee,
        ?AssistantConversation $conversation,
        ReportFilters $period,
        string $kind,
        int $monthsAhead,
        ?string $title = null,
        ?string $notes = null,
    ): AssistantReport {
        $kind = array_key_exists($kind, self::KINDS) ? $kind : 'forecast';
        $title = trim((string) $title) !== '' ? mb_substr(trim((string) $title), 0, 150) : self::KINDS[$kind];

        $forecasts = [];
        foreach (['revenue', 'won', 'bookings'] as $metric) {
            $forecasts[$metric] = $this->insights->forecast($metric, $monthsAhead, 24, $period);
        }

        $data = [
            'title' => $title,
            'kind' => $kind,
            'company' => $this->companyName(),
            'generated_at' => now()->locale('ar')->translatedFormat('j F Y، H:i'),
            'generated_by' => $employee->name,
            'scope' => $period->scopedToSelf ? 'أرقام '.$employee->name.' فقط' : 'كل الشركة',
            'months_ahead' => $monthsAhead,
            'range' => ['from' => $period->from->toDateString(), 'to' => $period->to->toDateString()],
            'headline' => $this->insights->headline($period),
            'previous' => $this->insights->headline($period->previous()),
            'forecasts' => $forecasts,
            'lost' => $kind === 'business_review' ? $this->insights->lostReasons($period, ! $period->scopedToSelf) : null,
            'campaigns' => $kind === 'business_review' ? $this->insights->campaigns($period, null, 10)['campaigns'] : [],
            'notes' => trim((string) $notes),
        ];

        $html = view('ai-assistant::reports.business', $data)->render();

        $path = 'ai-reports/'.now()->format('Y/m').'/'.Str::uuid().'.pdf';
        Storage::disk('local')->put($path, $this->render($html, $title));

        return AssistantReport::create([
            'employee_id' => $employee->id,
            'conversation_id' => $conversation?->id,
            'kind' => $kind,
            'title' => $title,
            'params' => [
                'from' => $data['range']['from'],
                'to' => $data['range']['to'],
                'months_ahead' => $monthsAhead,
                'scope' => $period->scopedToSelf ? 'own' : 'company',
                'forecast_totals' => array_map(fn (array $f) => $f['forecast_total'], $forecasts),
            ],
            'path' => $path,
            'size' => (int) Storage::disk('local')->size($path),
        ]);
    }

    private function render(string $html, string $title): string
    {
        $tempDir = storage_path('app/mpdf-tmp');
        File::ensureDirectoryExists($tempDir);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'default_font' => 'dejavusans',
            'directionality' => 'rtl',
            'tempDir' => $tempDir,
            'margin_top' => 14,
            'margin_bottom' => 16,
            'margin_left' => 12,
            'margin_right' => 12,
        ]);
        $mpdf->autoScriptToLang = true;
        $mpdf->autoLangToFont = true;
        $mpdf->SetTitle($title);
        $mpdf->SetFooter('{PAGENO} / {nbpg}');
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    private function companyName(): string
    {
        try {
            $name = (string) ($this->settingApi->footer()['site_name'] ?? '');
        } catch (Throwable) {
            $name = '';
        }

        return $name !== '' ? $name : (string) config('app.name');
    }

    /** Month label for the PDF, e.g. "2027-02" → "فبراير 2027". */
    public static function monthLabel(string $month): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month)->locale('ar')->translatedFormat('F Y');
    }
}
