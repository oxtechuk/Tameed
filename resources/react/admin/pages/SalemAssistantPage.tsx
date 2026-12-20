import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    AlarmClock,
    ArrowUp,
    CheckCircle2,
    Crown,
    Download,
    FileSpreadsheet,
    FileText,
    Lightbulb,
    Lock,
    MessageSquarePlus,
    MessagesSquare,
    Sparkles,
    Target,
    Trash2,
    TrendingDown,
    TrendingUp,
    UserPlus,
} from 'lucide-react';
import { apiClient } from '../api/client';
import { useAuth } from '../context/AuthContext';
import {
    type BriefingItem,
    type Dict,
    downloadFile,
    FileTypeIcon,
    Markdown,
    ResultCard,
    SALEM_BASE as BASE,
    SALEM_KEYS as KEYS,
    type SalemConfig,
    salemErrorText as errorText,
    useSalemChat,
    useSalemConfig,
} from '../components/salem/SalemChat';

const field = 'w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm text-[var(--text-primary)] focus:outline-hidden focus:border-[var(--tenant-primary)]';
const panel = 'rounded-[var(--radius-lg)] border border-[var(--border-default)] bg-[var(--surface-primary)] shadow-[var(--shadow-xs)]';

const BRIEFING_KEY = ['admin', 'salem', 'briefing'];

const TONES: Record<BriefingItem['tone'], { icon: React.ElementType; box: string; value: string }> = {
    danger: { icon: AlarmClock, box: 'bg-rose-50 text-rose-600', value: 'text-rose-700' },
    warning: { icon: TrendingDown, box: 'bg-amber-50 text-amber-600', value: 'text-amber-700' },
    info: { icon: UserPlus, box: 'bg-sky-50 text-sky-600', value: 'text-sky-700' },
    success: { icon: TrendingUp, box: 'bg-emerald-50 text-emerald-600', value: 'text-emerald-700' },
};

const PERIODS: { days: number; label: string }[] = [
    { days: 7, label: 'آخر 7 أيام' },
    { days: 30, label: 'آخر 30 يوم' },
    { days: 90, label: 'آخر 3 شهور' },
    { days: 365, label: 'آخر سنة' },
];

const greeting = (): string => {
    const hour = new Date().getHours();
    return hour < 12 ? 'صباح الخير' : 'مساء الخير';
};

/**
 * سالم: personal assistant of the admin and sales team (reads reports, CRM and campaigns),
 * with daily suggestions, Excel exports (every edition) and PDF reports (enterprise).
 */
export const SalemAssistantPage: React.FC = () => {
    const queryClient = useQueryClient();
    const { user } = useAuth();
    const { sessionId, lines, ask, startNew, open, isSending } = useSalemChat();
    const [input, setInput] = useState('');
    const endRef = useRef<HTMLDivElement>(null);

    const { data: config, isLoading } = useSalemConfig();

    const { data: conversations = [] } = useQuery({
        queryKey: KEYS.conversations,
        queryFn: async (): Promise<Dict[]> => (await apiClient.get(`${BASE}/conversations`)).data.data,
        enabled: !!config?.available,
    });

    const { data: briefing = [], isLoading: briefingLoading } = useQuery({
        queryKey: BRIEFING_KEY,
        queryFn: async (): Promise<BriefingItem[]> => (await apiClient.get(`${BASE}/briefing`)).data.data,
        enabled: !!config?.available,
        staleTime: 5 * 60 * 1000,
    });

    const remove = useMutation({
        mutationFn: async (id: string) => apiClient.delete(`${BASE}/conversations/${id}`),
        onSuccess: (_, id) => {
            if (id === sessionId) startNew();
            queryClient.invalidateQueries({ queryKey: KEYS.conversations });
        },
    });

    useEffect(() => {
        endRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
    }, [lines, isSending]);

    const submit = (text?: string) => {
        if (config?.ready && ask(text ?? input)) setInput('');
    };

    if (isLoading || !config) {
        return (
            <div className="flex justify-center py-20">
                <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-[var(--tenant-primary)]"></div>
            </div>
        );
    }

    if (!config.available) {
        return (
            <div className={`${panel} p-6`}>
                <p className="text-sm text-[var(--text-secondary)]">المساعد الشخصي غير متاح لحسابك. تواصل مع مدير النظام.</p>
            </div>
        );
    }

    const firstName = (user?.name ?? '').trim().split(/\s+/)[0] ?? '';
    const usage = config.daily_limit > 0 ? Math.min(100, Math.round((config.replies_today / config.daily_limit) * 100)) : 0;

    return (
        <div className="space-y-4">
            {/* Hero */}
            <div className="relative overflow-hidden rounded-[var(--radius-lg)] bg-gradient-to-br from-[var(--tenant-primary)] via-[var(--tenant-primary)] to-slate-900 p-5 text-white shadow-[var(--shadow-xs)]">
                <svg className="pointer-events-none absolute inset-0 h-full w-full opacity-15" viewBox="0 0 600 140" preserveAspectRatio="none" aria-hidden="true">
                    <circle cx="80" cy="20" r="70" stroke="white" strokeWidth="1.2" strokeDasharray="4 5" fill="none" />
                    <circle cx="30" cy="120" r="40" stroke="white" strokeWidth="1.2" fill="none" />
                    <path d="M0 110 C120 80 220 130 340 100 S520 70 600 90" stroke="white" strokeWidth="1.5" fill="none" />
                </svg>
                <div className="relative flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
                    <div className="flex items-center gap-3">
                        <span className="flex h-12 w-12 items-center justify-center rounded-2xl bg-white/15 ring-1 ring-white/25 backdrop-blur-sm">
                            <Sparkles className="h-6 w-6" />
                        </span>
                        <div>
                            <h1 className="text-xl font-bold">{config.name} <span className="text-sm font-normal text-white/75">مساعدك الشخصي</span></h1>
                            <p className="mt-0.5 text-xs text-white/75">
                                {config.can_view_all ? 'يقرأ أرقام الشركة كاملة' : 'يقرأ أرقامك وعملاءك وطلباتك فقط'}
                                {config.provider ? ` · ${config.provider}` : ''}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="min-w-[10rem] rounded-xl bg-white/10 px-3 py-2 ring-1 ring-white/15">
                            <div className="flex items-center justify-between text-[11px] text-white/80">
                                <span>رسائل اليوم</span>
                                <span className="font-semibold text-white">{config.replies_today}/{config.daily_limit}</span>
                            </div>
                            <div className="mt-1.5 h-1.5 rounded-full bg-white/20">
                                <div className="h-1.5 rounded-full bg-white" style={{ width: `${usage}%` }} />
                            </div>
                        </div>
                        <span className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-bold ${config.enterprise ? 'bg-gradient-to-r from-amber-300 to-yellow-400 text-amber-950' : 'bg-white/15 text-white ring-1 ring-white/20'}`}>
                            <Crown className="h-3.5 w-3.5" /> {config.enterprise ? 'Enterprise' : 'Standard'}
                        </span>
                    </div>
                </div>
            </div>

            {!config.ready && (
                <div className="rounded-[var(--radius-md)] border border-amber-200 bg-amber-50 px-4 py-2.5 text-xs text-amber-800">
                    {config.is_admin
                        ? 'سالم غير مفعّل بعد: من المساعد الذكي ← تبويب "سالم" اختر Gemini (بنفس مفتاح مساعد العملاء) أو أضف مفتاح Claude أو OpenAI. الاقتراحات وملفات Excel شغالة من غيره.'
                        : 'المحادثة مع سالم غير مفعّلة بعد. الاقتراحات وملفات Excel متاحة لك.'}
                </div>
            )}

            <div className="grid gap-4 xl:grid-cols-12">
                {/* Conversations */}
                <aside className={`${panel} order-2 flex flex-col overflow-hidden xl:order-1 xl:col-span-3 xl:h-[calc(100vh-15rem)]`}>
                    <div className="border-b border-[var(--border-default)] p-3">
                        <button type="button" onClick={startNew}
                            className="flex w-full items-center justify-center gap-2 rounded-[var(--radius-md)] bg-[var(--tenant-primary)] px-3 py-2 text-xs font-bold text-white hover:brightness-110">
                            <MessageSquarePlus className="h-4 w-4" /> محادثة جديدة
                        </button>
                    </div>
                    <p className="flex items-center gap-1.5 px-4 pt-3 pb-1 text-[11px] font-semibold text-[var(--text-muted)]">
                        <MessagesSquare className="h-3.5 w-3.5" /> المحادثات السابقة
                    </p>
                    <div className="max-h-72 flex-1 overflow-y-auto px-2 pb-2 xl:max-h-none">
                        {conversations.length === 0 && <p className="p-4 text-center text-xs text-[var(--text-muted)]">لا توجد محادثات سابقة</p>}
                        {conversations.map((c) => (
                            <div key={c.session_id}
                                className={`group flex items-start gap-2 rounded-[var(--radius-md)] px-2.5 py-2 text-xs hover:bg-[var(--surface-secondary)] ${sessionId === c.session_id ? 'bg-[var(--surface-secondary)] ring-1 ring-[var(--border-default)]' : ''}`}>
                                <button className="min-w-0 flex-1 text-start" onClick={() => open.mutate(c.session_id)}>
                                    <p className="truncate font-semibold text-[var(--text-primary)]">{c.title || 'محادثة'}</p>
                                    <p className="mt-0.5 text-[10px] text-[var(--text-muted)]">{c.last_activity_at ? new Date(c.last_activity_at).toLocaleString('ar-EG', { dateStyle: 'medium', timeStyle: 'short' }) : ''}</p>
                                </button>
                                <button title="حذف" className="text-[var(--text-muted)] opacity-0 hover:text-rose-600 group-hover:opacity-100"
                                    onClick={() => window.confirm('حذف المحادثة؟') && remove.mutate(c.session_id)}>
                                    <Trash2 className="h-3.5 w-3.5" />
                                </button>
                            </div>
                        ))}
                    </div>
                </aside>

                {/* Chat */}
                <section className={`${panel} order-1 flex flex-col overflow-hidden xl:order-2 xl:col-span-6 h-[calc(100vh-15rem)] min-h-[520px]`}>
                    <div className="flex-1 overflow-y-auto bg-[var(--surface-secondary)]/60 p-4">
                        {lines.length === 0 ? (
                            <div className="mx-auto max-w-2xl space-y-5 pt-2">
                                <div>
                                    <h2 className="text-2xl font-bold text-[var(--text-primary)]">{greeting()}{firstName ? ` يا ${firstName}` : ''} 👋</h2>
                                    <p className="mt-1 text-sm text-[var(--text-secondary)]">ده اللي محتاج انتباهك النهارده، اضغط على أي كارت وسالم يشرحلك ويقترح الخطوة الجاية.</p>
                                </div>

                                <div>
                                    <p className="mb-2 flex items-center gap-1.5 text-xs font-bold text-[var(--text-secondary)]">
                                        <Lightbulb className="h-4 w-4 text-amber-500" /> سالم يقترح
                                    </p>
                                    <div className="grid gap-2.5 sm:grid-cols-2">
                                        {briefingLoading && [0, 1, 2, 3].map((i) => <div key={i} className="h-24 animate-pulse rounded-[var(--radius-md)] bg-[var(--surface-primary)]" />)}
                                        {briefing.map((item) => <BriefingCard key={item.key} item={item} disabled={!config.ready} onAsk={() => submit(item.prompt)} />)}
                                        {!briefingLoading && briefing.length === 1 && (
                                            <div className="flex items-center gap-2 rounded-[var(--radius-md)] border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-800">
                                                <CheckCircle2 className="h-5 w-5 shrink-0" /> مفيش متابعات أو مهام متأخرة. شغل نضيف!
                                            </div>
                                        )}
                                    </div>
                                </div>

                                <div>
                                    <p className="mb-2 text-xs font-bold text-[var(--text-secondary)]">اسأل سالم</p>
                                    <div className="flex flex-wrap gap-2">
                                        {config.suggestions.map((s) => (
                                            <button key={s} disabled={!config.ready} onClick={() => submit(s)}
                                                className="rounded-full border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-1.5 text-xs hover:border-[var(--tenant-primary)] hover:text-[var(--tenant-primary)] disabled:opacity-50">
                                                {s}
                                            </button>
                                        ))}
                                        <button disabled={!config.ready} onClick={() => submit('اعملي ملف Excel بأداء آخر 30 يوم وقائمة العملاء')}
                                            className="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:border-emerald-400 disabled:opacity-50">
                                            <FileSpreadsheet className="h-3.5 w-3.5" /> اعملي ملف Excel
                                        </button>
                                    </div>
                                </div>
                            </div>
                        ) : (
                            <div className="space-y-4">
                                {lines.map((line, i) => (
                                    <div key={i} className={`flex ${line.role === 'user' ? 'justify-start' : 'justify-end'}`}>
                                        {line.role === 'model' && (
                                            <span className="order-2 ms-2 mt-1 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[var(--tenant-primary)]/10">
                                                <Sparkles className="h-3.5 w-3.5 text-[var(--tenant-primary)]" />
                                            </span>
                                        )}
                                        <div className={`max-w-[88%] rounded-2xl px-4 py-3 text-sm ${
                                            line.role === 'user'
                                                ? 'bg-[var(--tenant-primary)] text-white whitespace-pre-wrap'
                                                : 'w-full border border-[var(--border-default)] bg-[var(--surface-primary)] text-[var(--text-primary)]'
                                        }`}>
                                            {line.role === 'user' ? line.content : <Markdown text={line.content} />}
                                            {(line.cards ?? []).map((card, c) => <ResultCard key={c} card={card} />)}
                                        </div>
                                    </div>
                                ))}
                                {isSending && (
                                    <div className="flex justify-end">
                                        <div className="animate-pulse rounded-2xl border border-[var(--border-default)] bg-[var(--surface-primary)] px-4 py-3 text-xs text-[var(--text-muted)]">
                                            {config.name} يراجع البيانات…
                                        </div>
                                    </div>
                                )}
                                <div ref={endRef} />
                            </div>
                        )}
                    </div>

                    <div className="border-t border-[var(--border-default)] p-3">
                        <div className="flex items-end gap-2 rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] p-2 focus-within:border-[var(--tenant-primary)]">
                            <textarea
                                rows={2}
                                value={input}
                                disabled={!config.ready}
                                maxLength={4000}
                                onChange={(e) => setInput(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' && !e.shiftKey) {
                                        e.preventDefault();
                                        submit();
                                    }
                                }}
                                placeholder={`اسأل ${config.name} عن أرقامك، عملائك، أو اطلب ملف Excel / PDF…`}
                                className="flex-1 resize-none bg-transparent px-1 text-sm text-[var(--text-primary)] focus:outline-hidden disabled:opacity-50"
                            />
                            <button type="button" onClick={() => submit()} disabled={!config.ready || isSending || !input.trim()} aria-label="إرسال"
                                className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[var(--tenant-primary)] text-white hover:brightness-110 disabled:opacity-40">
                                <ArrowUp className="h-4 w-4" />
                            </button>
                        </div>
                        <p className="mt-1.5 text-center text-[10px] text-[var(--text-muted)]">الردود مولّدة بالذكاء الاصطناعي من بيانات النظام، راجع الأرقام المهمة قبل القرار.</p>
                    </div>
                </section>

                {/* Files */}
                <aside className="order-3 space-y-4 xl:col-span-3 xl:h-[calc(100vh-15rem)] xl:overflow-y-auto">
                    <ExcelExportCard config={config} />
                    <PdfReportCard config={config} />
                    <FilesCard />
                </aside>
            </div>
        </div>
    );
};

/* ------------------------------------------------------------------ suggestions */

const BriefingCard: React.FC<{ item: BriefingItem; disabled: boolean; onAsk: () => void }> = ({ item, disabled, onAsk }) => {
    const tone = TONES[item.tone] ?? TONES.info;
    const Icon = item.key === 'win_rate' ? Target : tone.icon;

    return (
        <button type="button" onClick={onAsk} disabled={disabled}
            className="group flex items-start gap-3 rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] p-3 text-start transition hover:border-[var(--tenant-primary)] hover:shadow-sm disabled:cursor-default disabled:hover:border-[var(--border-default)] disabled:hover:shadow-none">
            <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-xl ${tone.box}`}>
                <Icon className="h-5 w-5" />
            </span>
            <span className="min-w-0 flex-1">
                <span className="flex items-baseline gap-2">
                    <span className={`text-xl font-bold ${tone.value}`}>{item.value === null ? '—' : item.key === 'win_rate' ? `${item.value}%` : item.value}</span>
                    <span className="truncate text-xs font-semibold text-[var(--text-primary)]">{item.title}</span>
                </span>
                <span className="mt-0.5 block text-[11px] text-[var(--text-muted)]">{item.hint}</span>
                {!disabled && <span className="mt-1.5 inline-flex items-center gap-1 text-[11px] font-semibold text-[var(--tenant-primary)] opacity-80 group-hover:opacity-100"><Sparkles className="h-3 w-3" /> اسأل سالم</span>}
            </span>
        </button>
    );
};

/* ------------------------------------------------------------------ Excel (every edition) */

const ExcelExportCard: React.FC<{ config: SalemConfig }> = ({ config }) => {
    const queryClient = useQueryClient();
    const sections = config.export_sections ?? {};
    const defaults = useMemo(() => ['overview', 'leads'].filter((key) => key in sections), [sections]);
    const [selected, setSelected] = useState<string[]>(defaults);
    const [days, setDays] = useState(30);
    const [error, setError] = useState<string | null>(null);

    const create = useMutation({
        mutationFn: async () => (await apiClient.post(`${BASE}/exports`, { sections: selected, period_days: days })).data.data,
        onSuccess: (file) => {
            setError(null);
            queryClient.invalidateQueries({ queryKey: KEYS.reports });
            downloadFile(file.url, file.title, 'xlsx');
        },
        onError: (e) => setError(errorText(e)),
    });

    const toggle = (key: string) => setSelected((list) => (list.includes(key) ? list.filter((k) => k !== key) : [...list, key]));

    return (
        <div className={`${panel} p-4`}>
            <div className="mb-3 flex items-center gap-2.5">
                <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50"><FileSpreadsheet className="h-5 w-5 text-emerald-600" /></span>
                <div>
                    <p className="text-sm font-bold text-[var(--text-primary)]">ملف Excel</p>
                    <p className="text-[11px] text-[var(--text-muted)]">{config.can_view_all ? 'بيانات الشركة' : 'بياناتك أنت فقط'} · كل ورقة جدول</p>
                </div>
            </div>
            <div className="flex flex-wrap gap-1.5">
                {Object.entries(sections).map(([key, label]) => (
                    <button key={key} type="button" onClick={() => toggle(key)}
                        className={`rounded-full border px-2.5 py-1 text-[11px] font-semibold transition ${selected.includes(key) ? 'border-emerald-500 bg-emerald-50 text-emerald-800' : 'border-[var(--border-default)] text-[var(--text-secondary)] hover:border-emerald-300'}`}>
                        {selected.includes(key) && '✓ '}{label}
                    </button>
                ))}
            </div>
            <select value={days} onChange={(e) => setDays(Number(e.target.value))} className={`${field} mt-3 text-xs`}>
                {PERIODS.map((p) => <option key={p.days} value={p.days}>{p.label}</option>)}
            </select>
            <button type="button" onClick={() => create.mutate()} disabled={selected.length === 0 || create.isPending}
                className="mt-3 flex w-full items-center justify-center gap-2 rounded-[var(--radius-md)] bg-emerald-600 px-3 py-2 text-xs font-bold text-white hover:bg-emerald-700 disabled:opacity-50">
                {create.isPending ? <span className="h-4 w-4 animate-spin rounded-full border-2 border-white border-t-transparent" /> : <Download className="h-4 w-4" />}
                تحميل Excel
            </button>
            {error && <p className="mt-2 text-xs text-rose-700">{error}</p>}
        </div>
    );
};

/* ------------------------------------------------------------------ PDF (enterprise) */

const PdfReportCard: React.FC<{ config: SalemConfig }> = ({ config }) => {
    const queryClient = useQueryClient();
    const kinds = config.report_kinds ?? {};
    const [kind, setKind] = useState(Object.keys(kinds)[0] ?? 'forecast');
    const [months, setMonths] = useState(3);
    const [error, setError] = useState<string | null>(null);

    const create = useMutation({
        mutationFn: async () => (await apiClient.post(`${BASE}/reports`, { kind, months_ahead: months })).data.data,
        onSuccess: (report) => {
            setError(null);
            queryClient.invalidateQueries({ queryKey: KEYS.reports });
            downloadFile(report.url, report.title, 'pdf');
        },
        onError: (e) => setError(errorText(e)),
    });

    if (!config.enterprise) {
        return (
            <div className={`${panel} relative overflow-hidden p-4`}>
                <div className="flex items-center gap-2.5">
                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-rose-50"><FileText className="h-5 w-5 text-rose-600" /></span>
                    <div className="flex-1">
                        <p className="text-sm font-bold text-[var(--text-primary)]">تقارير PDF والتوقعات</p>
                        <p className="text-[11px] text-[var(--text-muted)]">توقع الإيراد والمبيعات وتقرير جاهز للإدارة</p>
                    </div>
                    <Lock className="h-4 w-4 text-[var(--text-muted)]" />
                </div>
                <p className="mt-3 inline-flex items-center gap-1.5 rounded-full bg-gradient-to-r from-amber-300 to-yellow-400 px-2.5 py-1 text-[11px] font-bold text-amber-950">
                    <Crown className="h-3.5 w-3.5" /> متاحة في نسخة Enterprise
                </p>
            </div>
        );
    }

    return (
        <div className={`${panel} p-4`}>
            <div className="mb-3 flex items-center gap-2.5">
                <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-rose-50"><FileText className="h-5 w-5 text-rose-600" /></span>
                <div>
                    <p className="text-sm font-bold text-[var(--text-primary)]">تقرير PDF</p>
                    <p className="text-[11px] text-[var(--text-muted)]">ملخص الأداء مع التوقعات</p>
                </div>
            </div>
            <select value={kind} onChange={(e) => setKind(e.target.value)} className={`${field} text-xs`}>
                {Object.entries(kinds).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </select>
            <div className="mt-2 flex items-center gap-2 text-xs">
                <span className="whitespace-nowrap">توقع لـ</span>
                <input type="number" min={1} max={12} value={months} onChange={(e) => setMonths(Math.min(12, Math.max(1, Number(e.target.value))))} className={`${field} text-xs`} />
                <span>شهر</span>
            </div>
            <button type="button" onClick={() => create.mutate()} disabled={!config.ready || create.isPending}
                className="mt-3 flex w-full items-center justify-center gap-2 rounded-[var(--radius-md)] bg-rose-600 px-3 py-2 text-xs font-bold text-white hover:bg-rose-700 disabled:opacity-50">
                {create.isPending ? <span className="h-4 w-4 animate-spin rounded-full border-2 border-white border-t-transparent" /> : <Download className="h-4 w-4" />}
                إنشاء وتحميل PDF
            </button>
            {error && <p className="mt-2 text-xs text-rose-700">{error}</p>}
        </div>
    );
};

/* ------------------------------------------------------------------ generated files */

const FilesCard: React.FC = () => {
    const { data: files = [] } = useQuery({
        queryKey: KEYS.reports,
        queryFn: async (): Promise<Dict[]> => (await apiClient.get(`${BASE}/reports`)).data.data,
    });

    return (
        <div className={`${panel} p-4`}>
            <p className="mb-2 text-sm font-bold text-[var(--text-primary)]">ملفاتي</p>
            {files.length === 0 && <p className="py-3 text-center text-xs text-[var(--text-muted)]">لسه مفيش ملفات. اطلب ملف من سالم أو استخدم الأزرار فوق.</p>}
            <div className="divide-y divide-[var(--border-default)]">
                {files.slice(0, 12).map((file) => (
                    <button key={file.id} type="button" onClick={() => downloadFile(file.url, file.title, file.format === 'xlsx' ? 'xlsx' : 'pdf')}
                        className="flex w-full items-center gap-2.5 py-2 text-start text-xs hover:text-[var(--tenant-primary)]">
                        <FileTypeIcon format={file.format} className="h-5 w-5" />
                        <span className="min-w-0 flex-1">
                            <span className="block truncate font-semibold">{file.title}</span>
                            <span className="block text-[10px] text-[var(--text-muted)]">
                                {file.format === 'xlsx' ? 'Excel' : 'PDF'} · {file.created_at ? new Date(file.created_at).toLocaleDateString('ar-EG') : ''}
                            </span>
                        </span>
                        <Download className="h-3.5 w-3.5 shrink-0 text-[var(--text-muted)]" />
                    </button>
                ))}
            </div>
        </div>
    );
};
