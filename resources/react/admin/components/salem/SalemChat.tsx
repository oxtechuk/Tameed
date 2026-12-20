import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { Download, FileSpreadsheet, FileText, UserRound } from 'lucide-react';
import { apiClient } from '../../api/client';
import { ReportChartCard } from '../reports/ReportCharts';
import { formatValue, type ReportChart, type ReportKpi } from '../reports/types';

/**
 * Shared chat plumbing of سالم (internal assistant): used by the full page (/admin/salem)
 * and by the side panel embedded in other pages (e.g. Leads).
 */

export type Dict = Record<string, any>;

export interface SalemConfig {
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
    /** Excel export sources this employee may use (report sections + "leads"), every edition. */
    export_sections: Record<string, string>;
    suggestions: string[];
}

export interface BriefingItem {
    key: string;
    tone: 'danger' | 'warning' | 'info' | 'success';
    value: number | null;
    title: string;
    hint: string;
    prompt: string;
}

export interface ChatLine {
    role: 'user' | 'model';
    content: string;
    cards?: Dict[];
}

export const SALEM_BASE = '/modules/ai-assistant/internal';
export const SALEM_KEYS = {
    config: ['admin', 'salem', 'config'],
    conversations: ['admin', 'salem', 'conversations'],
    reports: ['admin', 'salem', 'reports'],
};

export const salemErrorText = (e: unknown) => (e as any)?.response?.data?.message || (e as Error)?.message || 'Error';

export const useSalemConfig = (enabled = true) =>
    useQuery({
        queryKey: SALEM_KEYS.config,
        queryFn: async (): Promise<SalemConfig> => (await apiClient.get(`${SALEM_BASE}/config`)).data.data,
        enabled,
        retry: false,
        staleTime: 60 * 1000,
    });

/** One conversation with سالم: messages, sending, opening a saved conversation, starting over. */
export const useSalemChat = () => {
    const queryClient = useQueryClient();
    const [sessionId, setSessionId] = useState<string | null>(null);
    const [lines, setLines] = useState<ChatLine[]>([]);

    const send = useMutation({
        mutationFn: async ({ message, session }: { message: string; session: string | null }) =>
            (await apiClient.post(`${SALEM_BASE}/chat`, { message, session_id: session })).data.data,
        onSuccess: (res) => {
            setSessionId(res.session_id);
            setLines((l) => [...l, { role: 'model', content: res.reply ?? '', cards: res.cards ?? [] }]);
            queryClient.invalidateQueries({ queryKey: SALEM_KEYS.conversations });
            queryClient.invalidateQueries({ queryKey: SALEM_KEYS.config });
            if ((res.cards ?? []).some((card: Dict) => card.type === 'file')) {
                queryClient.invalidateQueries({ queryKey: SALEM_KEYS.reports });
            }
        },
        onError: (e) => setLines((l) => [...l, { role: 'model', content: `⚠️ ${salemErrorText(e)}` }]),
    });

    const open = useMutation({
        mutationFn: async (id: string) => (await apiClient.get(`${SALEM_BASE}/conversations/${id}`)).data.data,
        onSuccess: (res) => {
            setSessionId(res.session_id);
            setLines((res.messages ?? []).map((m: Dict) => ({ role: m.role, content: m.content ?? '', cards: m.cards ?? [] })));
        },
    });

    const startNew = () => {
        setSessionId(null);
        setLines([]);
    };

    /**
     * Sends a message; `fresh` starts a new conversation first (e.g. a question about another lead).
     * Returns false when nothing was sent (empty text or a reply still pending).
     */
    const ask = (text: string, fresh = false): boolean => {
        const message = text.trim();
        if (!message || send.isPending) {
            return false;
        }
        if (fresh) {
            setSessionId(null);
        }
        setLines((l) => [...(fresh ? [] : l), { role: 'user', content: message }]);
        send.mutate({ message, session: fresh ? null : sessionId });
        return true;
    };

    return { sessionId, lines, ask, startNew, open, isSending: send.isPending };
};

/* ------------------------------------------------------------------ files */

export type FileFormat = 'pdf' | 'xlsx';

/** Downloads through the authenticated axios client (session cookie), then saves the blob. */
export const downloadFile = async (url: string, title: string, format: FileFormat = 'pdf') => {
    const response = await apiClient.get(url, { responseType: 'blob' });
    const href = URL.createObjectURL(response.data as Blob);
    const link = document.createElement('a');
    link.href = href;
    link.download = `${title}.${format}`;
    link.click();
    URL.revokeObjectURL(href);
};

/** Colored file-type icon: green sheet for Excel, red page for PDF. */
export const FileTypeIcon: React.FC<{ format?: string; className?: string }> = ({ format, className = 'h-8 w-8' }) =>
    format === 'xlsx'
        ? <FileSpreadsheet className={`${className} shrink-0 text-emerald-600`} />
        : <FileText className={`${className} shrink-0 text-rose-600`} />;

/* ------------------------------------------------------------------ result cards */

const VERDICTS: Record<string, { label: string; className: string }> = {
    likely_success: { label: 'متوقع تنجح', className: 'bg-emerald-100 text-emerald-800' },
    likely_underperform: { label: 'متوقع أداء ضعيف', className: 'bg-rose-100 text-rose-800' },
    uncertain: { label: 'غير محسومة', className: 'bg-amber-100 text-amber-800' },
};
const CONFIDENCE: Record<string, string> = { high: 'ثقة عالية', medium: 'ثقة متوسطة', low: 'ثقة منخفضة' };

export const ResultCard: React.FC<{ card: Dict; compact?: boolean }> = ({ card, compact = false }) => {
    if (card.type === 'file') {
        return (
            <button
                onClick={() => downloadFile(card.url, card.title, card.format === 'xlsx' ? 'xlsx' : 'pdf')}
                className="mt-3 flex w-full items-center gap-3 rounded-xl border border-[var(--border-default)] bg-[var(--surface-secondary)] p-3 text-start hover:border-[var(--tenant-primary)]"
            >
                <FileTypeIcon format={card.format} />
                <span className="flex-1">
                    <span className="block text-sm font-semibold">{card.title}</span>
                    <span className="block text-[11px] text-[var(--text-muted)]">{card.format === 'xlsx' ? 'Excel' : 'PDF'} · {Math.max(1, Math.round((card.size ?? 0) / 1024))} KB</span>
                </span>
                <Download className="h-4 w-4" />
            </button>
        );
    }

    if (card.type === 'lead') {
        return (
            <Link
                to={`/admin/leads?search=${encodeURIComponent(card.phone || card.name || '')}`}
                className="mt-3 flex items-center gap-3 rounded-xl border border-[var(--border-default)] bg-[var(--surface-primary)] p-3 text-start hover:border-[var(--tenant-primary)]"
            >
                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[var(--tenant-primary)]/10">
                    <UserRound className="h-4 w-4 text-[var(--tenant-primary)]" />
                </span>
                <span className="min-w-0 flex-1">
                    <span className="block truncate text-sm font-semibold text-[var(--text-primary)]">{card.name} <span className="text-[11px] font-normal text-[var(--text-muted)]">#{card.lead_id}</span></span>
                    <span className="block text-[11px] text-[var(--text-muted)]">
                        {[card.status, card.assigned_to, `${card.bookings} طلب`, card.open_tasks ? `${card.open_tasks} مهمة مفتوحة` : null, card.last_contacted_at ? `آخر تواصل ${card.last_contacted_at}` : null]
                            .filter(Boolean)
                            .join(' · ')}
                    </span>
                </span>
            </Link>
        );
    }

    if (card.type === 'kpis' && Array.isArray(card.kpis)) {
        return (
            <div className={`mt-3 grid gap-2 ${compact ? 'grid-cols-2' : 'grid-cols-2 sm:grid-cols-4'}`}>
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
                        <span className={`${compact ? 'w-24' : 'w-40'} shrink-0 truncate`}>{bar.label}</span>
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

export const Markdown: React.FC<{ text: string }> = ({ text }) => {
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
