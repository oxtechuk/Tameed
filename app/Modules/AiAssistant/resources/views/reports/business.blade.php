@php
    use App\Modules\AiAssistant\Insights\PdfReportBuilder;

    $num = fn ($v, $d = 0) => $v === null ? '—' : number_format((float) $v, $d);
    $money = fn ($v) => $v === null ? '—' : number_format((float) $v, 0).' ر.س';
    $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 1).'%';
    $change = function ($now, $before) {
        if ($now === null || $before === null || (float) $before == 0.0) {
            return '';
        }
        $c = round(((float) $now - (float) $before) / abs((float) $before) * 100, 1);

        return '<span class="'.($c >= 0 ? 'up' : 'down').'">'.($c >= 0 ? '▲ ' : '▼ ').number_format(abs($c), 1).'%</span>';
    };
    $confidence = ['high' => 'عالية', 'medium' => 'متوسطة', 'low' => 'منخفضة'];
@endphp
<html dir="rtl" lang="ar">
<head>
<meta charset="utf-8">
<style>
    body { font-family: dejavusans; font-size: 10pt; color: #1f2937; direction: rtl; }
    h1 { font-size: 18pt; color: #0f172a; margin: 0 0 4px; }
    h2 { font-size: 13pt; color: #0f172a; border-bottom: 2px solid #2563eb; padding-bottom: 3px; margin: 18px 0 8px; }
    .muted { color: #64748b; font-size: 9pt; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
    th { background: #eff6ff; color: #1e3a8a; font-weight: bold; padding: 5px; border: 1px solid #dbeafe; text-align: right; }
    td { padding: 5px; border: 1px solid #e5e7eb; text-align: right; }
    .kpi td { border: none; background: #f8fafc; text-align: center; padding: 8px 4px; }
    .kpi .v { font-size: 14pt; font-weight: bold; color: #0f172a; }
    .kpi .l { font-size: 8.5pt; color: #64748b; }
    .up { color: #059669; font-size: 8.5pt; }
    .down { color: #dc2626; font-size: 8.5pt; }
    .bar { background: #3b82f6; height: 9px; }
    .bar.red { background: #ef4444; }
    .note { background: #f8fafc; border-right: 4px solid #2563eb; padding: 8px 10px; line-height: 1.7; }
    .forecast-row td { background: #f0f9ff; }
    .disclaimer { color: #94a3b8; font-size: 8pt; margin-top: 18px; line-height: 1.6; }
</style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <div class="muted">{{ $company }} — أعدّه المساعد سالم بطلب من {{ $generated_by }} — {{ $generated_at }}</div>
    <div class="muted">الفترة: {{ $range['from'] }} إلى {{ $range['to'] }} — النطاق: {{ $scope }} — التوقع لـ {{ $months_ahead }} شهر قادم</div>

    <h2>ملخص الفترة</h2>
    <table class="kpi">
        <tr>
            @foreach ([['leads', 'عملاء محتملون', 'num'], ['bookings', 'طلبات', 'num'], ['won', 'صفقات مكسوبة', 'num'], ['win_rate_percent', 'نسبة الإغلاق', 'pct'], ['commission', 'صافي العمولة', 'money']] as [$key, $label, $format])
                <td>
                    <div class="v">{{ $format === 'money' ? $money($headline[$key]) : ($format === 'pct' ? $pct($headline[$key]) : $num($headline[$key])) }}</div>
                    <div class="l">{{ $label }}</div>
                    @if ($format !== 'pct')
                        <div>{!! $change($headline[$key], $previous[$key]) !!}</div>
                    @endif
                </td>
            @endforeach
        </tr>
    </table>
    <div class="muted">النسب مقارنة بالفترة السابقة بنفس الطول.</div>

    @foreach ($forecasts as $metric => $forecast)
        <h2>توقع {{ $forecast['metric_label'] }}</h2>
        @php
            $max = max(1, ...array_map(fn ($p) => (float) $p['high'], $forecast['forecast']), ...array_map(fn ($p) => (float) $p['value'], $forecast['history']));
            $fmt = $forecast['is_money'] ? $money : fn ($v) => $num($v);
        @endphp
        <table>
            <tr><th style="width: 22%">الشهر</th><th style="width: 18%">القيمة</th><th style="width: 22%">النطاق المتوقع</th><th></th></tr>
            @foreach (array_slice($forecast['history'], -6) as $point)
                <tr>
                    <td>{{ PdfReportBuilder::monthLabel($point['month']) }}</td>
                    <td>{{ $fmt($point['value']) }}</td>
                    <td class="muted">فعلي</td>
                    <td><div class="bar" style="width: {{ round($point['value'] / $max * 100) }}%"></div></td>
                </tr>
            @endforeach
            @foreach ($forecast['forecast'] as $point)
                <tr class="forecast-row">
                    <td><b>{{ PdfReportBuilder::monthLabel($point['month']) }}</b></td>
                    <td><b>{{ $fmt($point['value']) }}</b></td>
                    <td>{{ $fmt($point['low']) }} – {{ $fmt($point['high']) }}</td>
                    <td><div class="bar red" style="width: {{ round($point['value'] / $max * 100) }}%"></div></td>
                </tr>
            @endforeach
        </table>
        <div class="muted">
            الإجمالي المتوقع: <b>{{ $fmt($forecast['forecast_total']) }}</b>
            @if ($forecast['change_vs_recent_percent'] !== null)
                ({{ $forecast['change_vs_recent_percent'] >= 0 ? '+' : '' }}{{ $forecast['change_vs_recent_percent'] }}% عن آخر {{ count($forecast['forecast']) }} شهر)
            @endif
            — الشهر الحالي حتى اليوم: {{ $fmt($forecast['current_month_to_date']) }}
            — درجة الثقة: {{ $confidence[$forecast['confidence']] ?? $forecast['confidence'] }} ({{ $forecast['history_months_used'] }} شهر بيانات)
        </div>
    @endforeach

    @if ($lost)
        <h2>أسباب الخسارة والرفض</h2>
        <div class="muted">
            خسران: {{ $num($lost['lost']) }} من {{ $num($lost['bookings']) }} طلب — الرفض البنكي: {{ $num($lost['bank_rejections']) }} ({{ $pct($lost['bank_rejection_share_of_lost_percent']) }} من الخسائر)
        </div>
        <table>
            <tr><th>السبب</th><th style="width: 12%">العدد</th><th style="width: 14%">من الخسائر</th><th style="width: 16%">الفترة السابقة</th></tr>
            @foreach (array_slice($lost['reasons'], 0, 8) as $reason)
                <tr>
                    <td>{{ $reason['reason'] }}</td>
                    <td>{{ $num($reason['count']) }}</td>
                    <td>{{ $pct($reason['share_of_lost_percent']) }}</td>
                    <td>{{ $num($reason['previous_period_count']) }}</td>
                </tr>
            @endforeach
        </table>
        @if (($lost['finance_profile']['bank_rejected']['count'] ?? 0) > 0)
            <table>
                <tr><th></th><th>متوسط القسط</th><th>متوسط الدفعة الأولى</th><th>متوسط السعر</th><th>متوسط المدة (سنوات)</th></tr>
                @foreach (['won' => 'المكسوب', 'bank_rejected' => 'المرفوض بنكياً'] as $key => $label)
                    @php $row = $lost['finance_profile'][$key]; @endphp
                    <tr>
                        <td>{{ $label }} ({{ $num($row['count']) }})</td>
                        <td>{{ $money($row['avg_monthly_installment']) }}</td>
                        <td>{{ $money($row['avg_down_payment']) }}</td>
                        <td>{{ $money($row['avg_total_price']) }}</td>
                        <td>{{ $num($row['avg_duration_years'], 1) }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    @endif

    @if ($campaigns !== [])
        <h2>أداء الحملات الإعلانية</h2>
        <table>
            <tr><th>الحملة</th><th>المنصة</th><th>الطلبات</th><th>مكسوب</th><th>خسران</th><th>نسبة الإغلاق</th><th>العمولة</th></tr>
            @foreach ($campaigns as $campaign)
                <tr>
                    <td>{{ $campaign['campaign'] }}</td>
                    <td>{{ $campaign['channel'] ?? '—' }}</td>
                    <td>{{ $num($campaign['bookings']) }}</td>
                    <td>{{ $num($campaign['won']) }}</td>
                    <td>{{ $num($campaign['lost']) }}</td>
                    <td>{{ $pct($campaign['win_rate_percent']) }}</td>
                    <td>{{ $money($campaign['commission']) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($notes !== '')
        <h2>قراءة المساعد سالم</h2>
        <div class="note">{!! nl2br(e($notes)) !!}</div>
    @endif

    <div class="disclaimer">
        التوقعات تقديرات إحصائية من بيانات النظام (اتجاه وموسمية)، والنطاق يغطي ~80% من الاحتمالات. لا تأخذ في الاعتبار أحداثاً خارجية مثل حملات جديدة أو تغيّر سياسات البنوك أو الأسعار.
        الإيراد = صافي العمولة من الصفقات المكسوبة، محسوب في شهر إغلاق الصفقة.
    </div>
</body>
</html>
