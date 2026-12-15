import React, { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Crown, Download, FileText, MessageSquarePlus, Send, Sparkles, Trash2 } from 'lucide-react';
import { apiClient } from '../api/client';
import { Card } from '../../shared/components/ui/Card';
import { Button } from '../../shared/components/ui/Button';
import { ReportChartCard } from '../components/reports/ReportCharts';
import { formatValue, type ReportChart, type ReportKpi } from '../components/reports/types';

type Dict = Record<string, any>;

interface SalemConfig {
    name: string;
    available: boolean;
    ready: boolean;
    is_admin: boolean;
    enterprise: boolean;
    can_view_all: boolean;
    provider: string | null;
    replies_today: number;
    daily_limit: number;
    report_kinds: Record<string, string>;
    suggestions: string[];
}

interface ChatLine {
    role: 'user' | 'model';
    content: string;
    cards?: Dict[];
}

const BASE = '/modules/ai-assistant/internal';
const KEYS = {
    config: ['admin', 'salem', 'config'],
    conversations: ['admin', 'salem', 'conversations'],
    reports: ['admin', 'salem', 'reports'],
};

const errorText = (e: unknown) => (e as any)?.response?.data?.message || (e as Error)?.message || 'Error';
const field = 'w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm text-[var(--text-primary)] focus:outline-hidden focus:border-[var(--tenant-primary)]';

/**
 * سالم: personal assistant of the admin and sales team (reads reports, CRM and campaigns).
 */
export const SalemAssistantPage: React.FC = () => {
    const queryClient = useQueryClient();
    const [sessionId, setSessionId] = useState<string | null>(null);
    const [lines, setLines] = useState<ChatLine[]>([]);
    const [input, setInput] = useState('');
    const endRef = useRef<HTMLDivElement>(null);

    const { data: config, isLoading } = useQuery({
        queryKey: KEYS.config,
        queryFn: async (): Promise<SalemConfig> => (await apiClient.get(`${BASE}/config`)).data.data,
    });

    const { data: conversations = [] } = useQuery({
        queryKey: KEYS.conversations,
        queryFn: async (): Promise<Dict[]> => (await apiClient.get(`${BASE}/conversations`)).data.data,
        enabled: !!config?.available,
    });

    const send = useMutation({
        mutationFn: async (message: string) => (await apiClient.post(`${BASE}/chat`, { message, session_id: sessionId })).data.data,
        onSuccess: (res) => {
            setSessionId(res.session_id);
            setLines((l) => [...l, { role: 'model', content: res.reply ?? '', cards: res.cards ?? [] }]);
            queryClient.invalidateQueries({ queryKey: KEYS.conversations });
            queryClient.invalidateQueries({ queryKey: KEYS.config });
            if ((res.cards ?? []).some((card: Dict) => card.type === 'file')) {
                queryClient.invalidateQueries({ queryKey: KEYS.reports });
            }
        },
        onError: (e) => setLines((l) => [...l, { role: 'model', content: `⚠️ ${errorText(e)}` }]),
    });

    const open = useMutation({
        mutationFn: async (id: string) => (await apiClient.get(`${BASE}/conversations/${id}`)).data.data,
        onSuccess: (res) => {
            setSessionId(res.session_id);
            setLines((res.messages ?? []).map((m: Dict) => ({ role: m.role, content: m.content ?? '', cards: m.cards ?? [] })));
        },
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
    }, [lines, send.isPending]);

    const startNew = () => {
        setSessionId(null);
        setLines([]);
    };

    const submit = (text?: string) => {
        const message = (text ?? input).trim();
        if (!message || send.isPending) return;
        setLines((l) => [...l, { role: 'user', content: message }]);
        setInput('');
        send.mutate(message);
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
            <Card title={config.name}>
                <p className="text-sm text-[var(--text-secondary)]">المساعد الشخصي غير متاح لحسابك. تواصل مع مدير النظام.</p>
            </Card>
        );
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div>
                    <h1 className="text-xl font-bold text-[var(--text-primary)] flex items-center gap-2">
                        <Sparkles className="h-6 w-6 text-[var(--tenant-primary)]" /> {config.name}
                        <span className="text-sm font-normal text-[var(--text-secondary)]">مساعدك الشخصي</span>
                    </h1>
                    <p className="text-xs text-[var(--text-secondary)] mt-1">
                        {config.can_view_all ? 'يقرأ أرقام الشركة كاملة' : 'يقرأ أرقامك وطلباتك فقط'}
                        {config.provider ? ` · ${config.provider}` : ''} · {config.replies_today}/{config.daily_limit} رسالة اليوم
                    </p>
                </div>
                {config.enterprise && (
                    <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-violet-100 text-violet-800">
                        <Crown className="h-4 w-4" /> Enterprise
                    </span>
                )}
            </div>

            {!config.ready && (
                <div className="rounded-[var(--radius-md)] px-4 py-2.5 text-xs bg-amber-50 text-amber-800">
                    {config.is_admin
                        ? 'سالم غير مفعّل بعد: أضف مفتاح Claude أو OpenAI من المساعد الذكي ← تبويب "سالم".'
                        : 'سالم غير مفعّل بعد. اطلب من مدير النظام تفعيله.'}
                </div>
            )}

            <div className="grid lg:grid-cols-4 gap-4">
                <div className="space-y-4 lg:col-span-1">
                    <Card padding="none">
                        <div className="p-3 border-b border-[var(--border-default)]">
                            <Button className="w-full" variant="outline" icon={<MessageSquarePlus className="h-4 w-4" />} onClick={startNew}>
                                محادثة جديدة
                            </Button>
                        </div>
                        <div className="max-h-[420px] overflow-y-auto divide-y divide-[var(--border-default)]">
                            {conversations.length === 0 && <p className="p-4 text-center text-xs text-[var(--text-muted)]">لا توجد محادثات سابقة</p>}
                            {conversations.map((c) => (
                                <div key={c.session_id} className={`group flex items-start gap-2 p-3 text-xs hover:bg-[var(--surface-secondary)] ${sessionId === c.session_id ? 'bg-[var(--surface-secondary)]' : ''}`}>
                                    <button className="flex-1 text-start min-w-0" onClick={() => open.mutate(c.session_id)}>
                                        <p className="font-semibold truncate text-[var(--text-primary)]">{c.title || 'محادثة'}</p>
                                        <p className="text-[var(--text-muted)] mt-0.5">{c.last_activity_at ? new Date(c.last_activity_at).toLocaleString('ar-EG') : ''}</p>
                                    </button>
                                    <button
                                        title="حذف"
                                        className="opacity-0 group-hover:opacity-100 text-[var(--text-muted)] hover:text-rose-600"
                                        onClick={() => window.confirm('حذف المحادثة؟') && remove.mutate(c.session_id)}
                                    >
                                        <Trash2 className="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    </Card>
                    {config.enterprise && <ReportsPanel kinds={config.report_kinds} disabled={!config.ready} />}
                </div>

                <Card className="lg:col-span-3" padding="none">
                    <div className="h-[calc(100vh-260px)] min-h-[440px] overflow-y-auto p-4 space-y-4 bg-[var(--surface-secondary)]">
                        {lines.length === 0 && (
                            <div className="max-w-xl mx-auto text-center pt-10">
                                <Sparkles className="h-10 w-10 mx-auto text-[var(--tenant-primary)]" />
                                <p className="mt-3 text-sm font-semibold text-[var(--text-primary)]">أهلاً، أنا {config.name}. اسألني عن أرقامك، طلباتك، أسباب الرفض، أو الحملات.</p>
                                <div className="mt-5 flex flex-wrap justify-center gap-2">
                                    {config.suggestions.map((s) => (
                                        <button
                                            key={s}
                                            disabled={!config.ready}
                                            onClick={() => submit(s)}
                                            className="rounded-full border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-1.5 text-xs hover:border-[var(--tenant-primary)] disabled:opacity-50"
                                        >
                                            {s}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}
                        {lines.map((line, i) => (
                            <div key={i} className={`flex ${line.role === 'user' ? 'justify-start' : 'justify-end'}`}>
                                <div
                                    className={`max-w-[92%] rounded-2xl px-4 py-3 text-sm ${
                                        line.role === 'user'
                                            ? 'bg-[var(--tenant-primary)] text-white whitespace-pre-wrap'
                                            : 'bg-[var(--surface-primary)] text-[var(--text-primary)] border border-[var(--border-default)] w-full'
                                    }`}
                                >
                                    {line.role === 'user' ? line.content : <Markdown text={line.content} />}
                                    {(line.cards ?? []).map((card, c) => (
                                        <ResultCard key={c} card={card} />
                                    ))}
                                </div>
                            </div>
                        ))}
                        {send.isPending && (
                            <div className="flex justify-end">
                                <div className="rounded-2xl px-4 py-3 text-xs bg-[var(--surface-primary)] border border-[var(--border-default)] text-[var(--text-muted)] animate-pulse">
                                    {config.name} يراجع البيانات…
                                </div>
                            </div>
                        )}
                        <div ref={endRef} />
                    </div>
                    <div className="flex gap-2 p-3 border-t border-[var(--border-default)]">
                        <textarea
                            rows={1}
                            value={input}
                            disabled={!config.ready}
                            onChange={(e) => setInput(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' && !e.shiftKey) {
                                    e.preventDefault();
                                    submit();
                                }
                            }}
                            placeholder={`اسأل ${config.name}…`}
                            className={`${field} resize-none`}
                        />
                        <Button onClick={() => submit()} loading={send.isPending} disabled={!config.ready} icon={<Send className="h-4 w-4" />}>
                            إرسال
                        </Button>
                    </div>
                </Card>
            </div>
        </div>
    );
};

/* ------------------------------------------------------------------ PDF reports (enterprise) */

const ReportsPanel: React.FC<{ kinds: Record<string, string>; disabled: boolean }> = ({ kinds, disabled }) => {
    const queryClient = useQueryClient();
    const [kind, setKind] = useState(Object.keys(kinds)[0] ?? 'forecast');
    const [months, setMonths] = useState(3);
    const [error, setError] = useState<string | null>(null);

    const { data: reports = [] } = useQuery({
        queryKey: KEYS.reports,
        queryFn: async (): Promise<Dict[]> => (await apiClient.get(`${BASE}/reports`)).data.data,
    });

    const create = useMutation({
        mutationFn: async () => (await apiClient.post(`${BASE}/reports`, { kind, months_ahead: months })).data.data,
        onSuccess: (report) => {
            setError(null);
            queryClient.invalidateQueries({ queryKey: KEYS.reports });
            downloadFile(report.url, report.title);
        },
        onError: (e) => setError(errorText(e)),
    });

    return (
        <Card title="تقارير PDF" subtitle="توقعات الإيرادات والأداء، جاهزة للتحميل">
            <div className="space-y-3">
                <select value={kind} onChange={(e) => setKind(e.target.value)} className={field}>
                    {Object.entries(kinds).map(([key, label]) => (
                        <option key={key} value={key}>{label}</option>
                    ))}
                </select>
                <div className="flex items-center gap-2 text-xs">
                    <span className="whitespace-nowrap">توقع لـ</span>
                    <input type="number" min={1} max={12} value={months} onChange={(e) => setMonths(Math.min(12, Math.max(1, Number(e.target.value))))} className={field} />
                    <span>شهر</span>
                </div>
                <Button className="w-full" loading={create.isPending} disabled={disabled} icon={<FileText className="h-4 w-4" />} onClick={() => create.mutate()}>
                    إنشاء وتحميل
                </Button>
                {error && <p className="text-xs text-rose-700">{error}</p>}
                <div className="divide-y divide-[var(--border-default)]">
                    {reports.slice(0, 8).map((r) => (
                        <button key={r.id} onClick={() => downloadFile(r.url, r.title)} className="w-full flex items-center gap-2 py-2 text-start text-xs hover:text-[var(--tenant-primary)]">
                            <Download className="h-3.5 w-3.5 shrink-0" />
                            <span className="flex-1 truncate">{r.title}</span>
                            <span className="text-[var(--text-muted)]">{r.created_at ? new Date(r.created_at).toLocaleDateString('ar-EG') : ''}</span>
                        </button>
                    ))}
                </div>
            </div>
        </Card>
    );
};

/** Downloads through the authenticated axios client (session cookie), then saves the blob. */
const downloadFile = async (url: string, title: string) => {
    const response = await apiClient.get(url, { responseType: 'blob' });
    const href = URL.createObjectURL(response.data as Blob);
    const link = document.createElement('a');
    link.href = href;
    link.download = `${title}.pdf`;
    link.click();
    URL.revokeObjectURL(href);
};

/* ------------------------------------------------------------------ result cards */

const VERDICTS: Record<string, { label: string; className: string }> = {
    likely_success: { label: 'متوقع تنجح', className: 'bg-emerald-100 text-emerald-800' },
    likely_underperform: { label: 'متوقع أداء ضعيف', className: 'bg-rose-100 text-rose-800' },
    uncertain: { label: 'غير محسومة', className: 'bg-amber-100 text-amber-800' },
};
const CONFIDENCE: Record<string, string> = { high: 'ثقة عالية', medium: 'ثقة متوسطة', low: 'ثقة منخفضة' };

const ResultCard: React.FC<{ card: Dict }> = ({ card }) => {
    if (card.type === 'file') {
        return (
            <button
                onClick={() => downloadFile(card.url, card.title)}
                className="mt-3 flex w-full items-center gap-3 rounded-xl border border-[var(--border-default)] bg-[var(--surface-secondary)] p-3 text-start hover:border-[var(--tenant-primary)]"
            >
                <FileText className="h-8 w-8 text-rose-600 shrink-0" />
                <span className="flex-1">
                    <span className="block text-sm font-semibold">{card.title}</span>
                    <span className="block text-[11px] text-[var(--text-muted)]">PDF · {Math.max(1, Math.round((card.size ?? 0) / 1024))} KB</span>
                </span>
                <Download className="h-4 w-4" />
            </button>
        );
    }

    if (card.type === 'kpis' && Array.isArray(card.kpis)) {
        return (
            <div className="mt-3 grid grid-cols-2 sm:grid-cols-4 gap-2">
                {(card.kpis as ReportKpi[]).slice(0, 8).map((kpi) => (
                    <div key={kpi.key} className="rounded-lg bg-[var(--surface-secondary)] p-2">
                        <p className="text-[10px] text-[var(--text-muted)]">{kpi.label}</p>
                        <p className="text-sm font-bold">{formatValue(kpi.value, kpi.format)}</p>
                        {kpi.change !== null && (
                            <p className={`text-[10px] ${(kpi.change >= 0) !== kpi.lower_is_better ? 'text-emerald-700' : 'text-rose-700'}`}>
                                {kpi.change >= 0 ? '▲' : '▼'} {Math.abs(kpi.change)}{kpi.format === 'percent' ? ' نقطة' : '%'}
                            </p>
                        )}
                    </div>
                ))}
            </div>
        );
    }

    if (card.type === 'forecast') {
        const chart: ReportChart = {
            key: 'forecast',
            title: card.title,
            type: 'line',
            format: card.is_money ? 'money' : 'number',
            // One continuous line (actual months, then forecast months); the bands open where the forecast starts.
            series: [
                { key: 'value', label: 'فعلي ← متوقع' },
                { key: 'low', label: 'أدنى متوقع' },
                { key: 'high', label: 'أعلى متوقع' },
            ],
            points: [
                ...(card.history ?? []).map((p: Dict) => ({ label: p.month, values: { value: p.value, low: p.value, high: p.value } })),
                ...(card.forecast ?? []).map((p: Dict) => ({ label: `${p.month} (توقع)`, values: { value: p.value, low: p.low, high: p.high } })),
            ],
        };

        return (
            <div className="mt-3">
                <ReportChartCard chart={chart} />
                <p className="mt-1 text-[11px] text-[var(--text-muted)]">{CONFIDENCE[card.confidence] ?? ''} · النطاق يغطي ~80% من الاحتمالات</p>
            </div>
        );
    }

    if (card.type === 'bars' && Array.isArray(card.bars) && card.bars.length > 0) {
        const max = Math.max(1, ...card.bars.map((b: Dict) => Number(b.value) || 0));
        return (
            <div className="mt-3 space-y-1.5 rounded-lg bg-[var(--surface-secondary)] p-3">
                <p className="text-xs font-semibold mb-2">{card.title}</p>
                {card.bars.map((bar: Dict) => (
                    <div key={bar.label} className="flex items-center gap-2 text-[11px]">
                        <span className="w-40 shrink-0 truncate">{bar.label}</span>
                        <div className="flex-1 h-2.5 rounded bg-[var(--surface-primary)]">
                            <div className={`h-2.5 rounded ${bar.highlight ? 'bg-rose-500' : 'bg-[var(--tenant-primary)]'}`} style={{ width: `${(Number(bar.value) / max) * 100}%` }} />
                        </div>
                        <span className="w-8 text-end font-semibold">{bar.value}</span>
                    </div>
                ))}
            </div>
        );
    }

    if (card.type === 'campaign_outlook') {
        const verdict = VERDICTS[card.verdict] ?? VERDICTS.uncertain;
        return (
            <div className="mt-3 flex flex-wrap items-center gap-3 rounded-lg bg-[var(--surface-secondary)] p-3 text-xs">
                <span className="font-semibold" dir="ltr">{card.campaign}</span>
                <span className={`rounded-full px-2.5 py-0.5 font-semibold ${verdict.className}`}>{verdict.label}</span>
                <span>احتمال النجاح: <b>{card.probability}%</b></span>
                <span>نسبة الإغلاق المتوقعة: <b>{card.expected_win_rate}%</b></span>
                <span className="text-[var(--text-muted)]">{CONFIDENCE[card.confidence] ?? ''}</span>
            </div>
        );
    }

    return null;
};

/* ------------------------------------------------------------------ minimal markdown (no HTML injection) */

const inline = (text: string): React.ReactNode[] =>
    text.split(/(\*\*[^*]+\*\*|`[^`]+`)/g).map((part, i) => {
        if (part.startsWith('**') && part.endsWith('**')) return <strong key={i}>{part.slice(2, -2)}</strong>;
        if (part.startsWith('`') && part.endsWith('`')) return <code key={i} className="rounded bg-[var(--surface-secondary)] px-1 text-[12px]">{part.slice(1, -1)}</code>;
        return <React.Fragment key={i}>{part}</React.Fragment>;
    });

const Markdown: React.FC<{ text: string }> = ({ text }) => {
    const blocks: React.ReactNode[] = [];
    const rows = text.split('\n');

    for (let i = 0; i < rows.length; i++) {
        const row = rows[i];
        const trimmed = row.trim();

        if (trimmed.startsWith('|') && rows[i + 1]?.trim().match(/^\|?\s*:?-{2,}/)) {
            const cells = (r: string) => r.trim().replace(/^\||\|$/g, '').split('|').map((c) => c.trim());
            const head = cells(row);
            const body: string[][] = [];
            i += 2;
            while (i < rows.length && rows[i].trim().startsWith('|')) body.push(cells(rows[i++]));
            i--;
            blocks.push(
                <div key={blocks.length} className="my-2 overflow-x-auto">
                    <table className="w-full text-xs border-collapse">
                        <thead>
                            <tr>{head.map((h, k) => <th key={k} className="border border-[var(--border-default)] bg-[var(--surface-secondary)] px-2 py-1 text-start">{inline(h)}</th>)}</tr>
                        </thead>
                        <tbody>
                            {body.map((r, k) => (
                                <tr key={k}>{r.map((c, j) => <td key={j} className="border border-[var(--border-default)] px-2 py-1">{inline(c)}</td>)}</tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            );
            continue;
        }

        if (/^#{1,4}\s/.test(trimmed)) {
            blocks.push(<p key={blocks.length} className="font-bold mt-3 mb-1">{inline(trimmed.replace(/^#+\s/, ''))}</p>);
        } else if (/^([-*•]|\d+[.)])\s/.test(trimmed)) {
            blocks.push(
                <div key={blocks.length} className="flex gap-2 ps-1 leading-7">
                    <span className="text-[var(--tenant-primary)]">{/^\d/.test(trimmed) ? trimmed.match(/^\d+/)?.[0] + '.' : '•'}</span>
                    <span>{inline(trimmed.replace(/^([-*•]|\d+[.)])\s/, ''))}</span>
                </div>
            );
        } else if (trimmed === '') {
            blocks.push(<div key={blocks.length} className="h-2" />);
        } else {
            blocks.push(<p key={blocks.length} className="leading-7">{inline(row)}</p>);
        }
    }

    return <div>{blocks}</div>;
};
