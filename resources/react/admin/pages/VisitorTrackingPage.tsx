import React, { useEffect, useMemo, useState } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';
import { BarChart3, Code2, Cookie, Copy, Route as RouteIcon, Save, Search, Settings2, Users } from 'lucide-react';
import { apiClient } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { Card } from '../../shared/components/ui/Card';
import { Button } from '../../shared/components/ui/Button';
import { Modal } from '../../shared/components/ui/Modal';
import { Pagination } from '../../shared/components/ui/Pagination';
import { useDebouncedValue } from '../../shared/hooks/useDebouncedValue';
import { ReportChartCard } from '../components/reports/ReportCharts';
import { ReportTable } from '../components/reports/ReportTable';
import { formatValue, type ReportChart, type ReportTableData, type ValueFormat } from '../components/reports/types';
import {
    DeviceIcon,
    VisitorJourney,
    useDateFormatter,
    useDuration,
    type JourneyPayload,
    type JourneyVisitor,
} from '../components/visitor-tracking/VisitorJourney';

type Dict = Record<string, any>;

interface Stats {
    range: { from: string; to: string };
    totals: Record<string, number | null>;
    consent: { decisions: number; accept_all: number; reject_all: number; custom: number; analytics_rate: number | null; marketing_rate: number | null };
    daily: { day: string; sessions: number; visitors: number; pageviews: number }[];
    channels: { channel: string; sessions: number; visitors: number; leads: number; conversion_rate: number | null }[];
    campaigns: { campaign: string; source: string; sessions: number; visitors: number }[];
    top_pages: { path: string; views: number; visitors: number }[];
    top_cars: { name: string; views: number; visitors: number }[];
    events: { type: string; count: number; visitors: number }[];
    devices: { device: string; sessions: number }[];
}

interface SettingsPayload {
    settings: Dict;
    modes: string[];
    positions: string[];
    integration: { config_url: string; core_script: string; tracking_script: string };
}

const BASE = '/modules/visitor-tracking';
const SETTINGS_KEY = ['admin', 'visitor-tracking', 'settings'];
const TEXT_FIELDS = [
    'title', 'text', 'accept', 'reject', 'customize', 'save', 'policy_link', 'settings_button',
    'necessary_label', 'necessary_desc', 'analytics_label', 'analytics_desc', 'marketing_label', 'marketing_desc',
] as const;
const LONG_FIELDS = new Set(['text', 'necessary_desc', 'analytics_desc', 'marketing_desc']);

const field = 'w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm text-[var(--text-primary)] focus:outline-hidden focus:border-[var(--tenant-primary)]';
const errorText = (e: unknown) => (e as any)?.response?.data?.message || (e as Error)?.message || 'Error';

const table = (key: string, title: string, columns: { key: string; label: string; format?: ValueFormat }[], rows: Dict[]): ReportTableData => ({
    key,
    title,
    subtitle: null,
    columns: columns.map((c) => ({ ...c, format: c.format ?? 'text' })),
    rows,
});

/* ------------------------------------------------------------------ Overview */

const Overview: React.FC = () => {
    const { t } = useTranslation('admin');
    const [days, setDays] = useState(30);
    const formatDuration = useDuration();

    const { data, isLoading } = useQuery({
        queryKey: ['admin', 'visitor-tracking', 'stats', days],
        queryFn: async (): Promise<Stats> => {
            const to = new Date();
            const from = new Date(Date.now() - (days - 1) * 864e5);
            const iso = (d: Date) => d.toISOString().slice(0, 10);
            return (await apiClient.get(`${BASE}/stats`, { params: { from: iso(from), to: iso(to) } })).data.data;
        },
        placeholderData: keepPreviousData,
    });

    if (isLoading || !data) {
        return <div className="py-20 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</div>;
    }

    const k = data.totals;
    const kpis: { label: string; value: string }[] = [
        { label: t('visitors.kpi_visitors'), value: formatValue(k.visitors) },
        { label: t('visitors.kpi_new_visitors'), value: formatValue(k.new_visitors) },
        { label: t('visitors.kpi_sessions'), value: formatValue(k.sessions) },
        { label: t('visitors.kpi_pageviews'), value: formatValue(k.pageviews) },
        { label: t('visitors.kpi_avg_duration'), value: formatDuration(Number(k.avg_duration ?? 0)) },
        { label: t('visitors.kpi_bounce'), value: formatValue(k.bounce_rate, 'percent') },
        { label: t('visitors.kpi_leads'), value: formatValue(k.leads) },
        { label: t('visitors.kpi_conversion'), value: formatValue(k.conversion_rate, 'percent') },
    ];

    const daily: ReportChart = {
        key: 'daily',
        title: t('visitors.daily_title'),
        type: 'line',
        format: 'number',
        series: [
            { key: 'sessions', label: t('visitors.kpi_sessions') },
            { key: 'visitors', label: t('visitors.kpi_visitors') },
        ],
        points: data.daily.map((d) => ({ label: d.day, values: { sessions: d.sessions, visitors: d.visitors } })),
    };

    const consentTotal = Math.max(1, data.consent.decisions);
    const consentParts = [
        { key: 'accept_all', value: data.consent.accept_all, color: 'bg-emerald-500' },
        { key: 'custom', value: data.consent.custom, color: 'bg-amber-400' },
        { key: 'reject_all', value: data.consent.reject_all, color: 'bg-rose-400' },
    ];

    return (
        <div className="space-y-5">
            <div className="flex justify-end">
                <div className="inline-flex rounded-xl bg-[var(--surface-secondary)] p-1 text-xs font-semibold">
                    {[7, 30, 90].map((d) => (
                        <button key={d} type="button" onClick={() => setDays(d)}
                            className={`rounded-lg px-3 py-1 ${days === d ? 'bg-[var(--surface-primary)] text-[var(--text-primary)] shadow-2xs' : 'text-[var(--text-muted)]'}`}>
                            {t(`visitors.range_${d}`)}
                        </button>
                    ))}
                </div>
            </div>

            <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                {kpis.map((kpi) => (
                    <div key={kpi.label} className="rounded-[var(--radius-lg)] border border-[var(--border-default)] bg-[var(--surface-primary)] p-4 shadow-[var(--shadow-xs)]">
                        <p className="text-[11px] font-semibold text-[var(--text-muted)]">{kpi.label}</p>
                        <p className="mt-1 text-xl font-bold text-[var(--text-primary)]">{kpi.value}</p>
                    </div>
                ))}
            </div>

            <div className="grid gap-5 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    {data.daily.length > 0 ? <ReportChartCard chart={daily} /> : (
                        <Card title={t('visitors.daily_title')}><p className="py-10 text-center text-xs text-[var(--text-muted)]">{t('visitors.no_data')}</p></Card>
                    )}
                </div>
                <Card title={t('visitors.consent_title')}>
                    {data.consent.decisions === 0 ? (
                        <p className="py-6 text-center text-xs text-[var(--text-muted)]">{t('visitors.no_data')}</p>
                    ) : (
                        <div className="space-y-4">
                            <div className="flex h-3 overflow-hidden rounded-full bg-[var(--surface-secondary)]">
                                {consentParts.map((p) => (
                                    <div key={p.key} className={p.color} style={{ width: `${(p.value / consentTotal) * 100}%` }} />
                                ))}
                            </div>
                            <ul className="space-y-1.5 text-xs">
                                {consentParts.map((p) => (
                                    <li key={p.key} className="flex items-center justify-between">
                                        <span className="flex items-center gap-2"><span className={`h-2.5 w-2.5 rounded-full ${p.color}`} />{t(`visitors.consent_${p.key}`)}</span>
                                        <span className="font-bold">{formatValue(p.value)}</span>
                                    </li>
                                ))}
                            </ul>
                            <div className="grid grid-cols-2 gap-2 border-t border-[var(--border-default)] pt-3 text-center">
                                <div><p className="text-lg font-bold">{formatValue(data.consent.analytics_rate, 'percent')}</p><p className="text-[10px] text-[var(--text-muted)]">{t('visitors.consent_analytics_rate')}</p></div>
                                <div><p className="text-lg font-bold">{formatValue(data.consent.marketing_rate, 'percent')}</p><p className="text-[10px] text-[var(--text-muted)]">{t('visitors.consent_marketing_rate')}</p></div>
                            </div>
                        </div>
                    )}
                </Card>
            </div>

            <div className="grid gap-5 lg:grid-cols-2">
                <ReportTable table={table('channels', t('visitors.channels_title'), [
                    { key: 'channel', label: t('visitors.col_channel') },
                    { key: 'sessions', label: t('visitors.col_sessions'), format: 'number' },
                    { key: 'visitors', label: t('visitors.col_visitors'), format: 'number' },
                    { key: 'leads', label: t('visitors.col_leads'), format: 'number' },
                    { key: 'conversion_rate', label: t('visitors.col_conversion'), format: 'percent' },
                ], data.channels)} />
                <ReportTable table={table('cars', t('visitors.cars_title'), [
                    { key: 'name', label: t('visitors.col_car') },
                    { key: 'views', label: t('visitors.col_views'), format: 'number' },
                    { key: 'visitors', label: t('visitors.col_visitors'), format: 'number' },
                ], data.top_cars)} />
                <ReportTable table={table('pages', t('visitors.pages_title'), [
                    { key: 'path', label: t('visitors.col_page') },
                    { key: 'views', label: t('visitors.col_views'), format: 'number' },
                    { key: 'visitors', label: t('visitors.col_visitors'), format: 'number' },
                ], data.top_pages)} />
                <ReportTable table={table('campaigns', t('visitors.campaigns_title'), [
                    { key: 'campaign', label: t('visitors.col_campaign') },
                    { key: 'source', label: t('visitors.col_source') },
                    { key: 'sessions', label: t('visitors.col_sessions'), format: 'number' },
                    { key: 'visitors', label: t('visitors.col_visitors'), format: 'number' },
                ], data.campaigns)} />
                <ReportTable table={table('events', t('visitors.events_title'), [
                    { key: 'type', label: t('visitors.col_event') },
                    { key: 'count', label: t('visitors.col_count'), format: 'number' },
                    { key: 'visitors', label: t('visitors.col_visitors'), format: 'number' },
                ], data.events.map((e) => ({ ...e, type: t(`visitors.event_types.${e.type}`, { defaultValue: e.type }) })))} />
                <ReportTable table={table('devices', t('visitors.devices_title'), [
                    { key: 'device', label: t('visitors.devices_title') },
                    { key: 'sessions', label: t('visitors.col_sessions'), format: 'number' },
                ], data.devices.map((d) => ({ ...d, device: t(`visitors.devices.${d.device}`, { defaultValue: d.device }) })))} />
            </div>
        </div>
    );
};

/* ------------------------------------------------------------------ Visitors */

const VisitorsList: React.FC = () => {
    const { t } = useTranslation('admin');
    const formatDate = useDateFormatter();
    const [search, setSearch] = useState('');
    const [identified, setIdentified] = useState(false);
    const [page, setPage] = useState(1);
    const [selected, setSelected] = useState<JourneyVisitor | null>(null);
    const debouncedSearch = useDebouncedValue(search, 300);

    const { data, isLoading } = useQuery({
        queryKey: ['admin', 'visitor-tracking', 'visitors', { page, search: debouncedSearch, identified }],
        queryFn: async () => (await apiClient.get(`${BASE}/visitors`, { params: { page, search: debouncedSearch || undefined, identified: identified ? 1 : undefined } })).data,
        placeholderData: keepPreviousData,
    });

    const { data: journey, isLoading: journeyLoading } = useQuery({
        queryKey: ['admin', 'visitor-tracking', 'visitor', selected?.id],
        queryFn: async (): Promise<JourneyPayload> => (await apiClient.get(`${BASE}/visitors/${selected?.id}`)).data.data,
        enabled: selected !== null,
    });

    const visitors: JourneyVisitor[] = data?.data ?? [];
    const meta = data?.meta;

    return (
        <div className="space-y-4">
            <div className="flex flex-col gap-3 rounded-[var(--radius-lg)] border border-[var(--border-default)] bg-[var(--surface-primary)] p-4 sm:flex-row sm:items-center sm:justify-between">
                <div className="relative w-full sm:w-80">
                    <Search className="absolute start-3 top-2.5 h-4 w-4 text-[var(--text-muted)]" />
                    <input value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} placeholder={t('visitors.search_ph')}
                        className="w-full ps-9 pe-3 py-1.5 text-xs rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] focus:outline-hidden focus:border-[var(--tenant-primary)]" />
                </div>
                <label className="flex items-center gap-2 text-xs font-semibold text-[var(--text-secondary)]">
                    <input type="checkbox" checked={identified} onChange={(e) => { setIdentified(e.target.checked); setPage(1); }} />
                    {t('visitors.identified_only')}
                </label>
            </div>

            <Card padding="none">
                {isLoading ? (
                    <div className="py-16 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</div>
                ) : visitors.length === 0 ? (
                    <div className="py-16 text-center text-xs text-[var(--text-muted)]">{t('visitors.no_data')}</div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs">
                            <thead className="border-b border-[var(--border-default)] bg-[var(--surface-secondary)] font-semibold text-[var(--text-secondary)]">
                                <tr>
                                    <th className="px-4 py-3 text-start">{t('visitors.col_visitor')}</th>
                                    <th className="px-4 py-3 text-start">{t('visitors.col_first_source')}</th>
                                    <th className="px-4 py-3 text-start">{t('visitors.col_activity')}</th>
                                    <th className="px-4 py-3 text-start">{t('visitors.col_last_seen')}</th>
                                    <th className="px-4 py-3" />
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[var(--border-default)] text-[var(--text-secondary)]">
                                {visitors.map((v) => (
                                    <tr key={v.id} className="hover:bg-[var(--surface-secondary)]/50">
                                        <td className="px-4 py-3">
                                            <div className="flex items-center gap-2">
                                                <span className="flex h-7 w-7 items-center justify-center rounded-full bg-[var(--surface-secondary)] text-[var(--text-muted)]">
                                                    <DeviceIcon device={v.device} />
                                                </span>
                                                <div>
                                                    <p className="font-semibold text-[var(--text-primary)]">{v.lead?.client_name ?? v.name ?? t('visitors.anonymous')}</p>
                                                    {(v.lead?.client_phone ?? v.phone) && <p className="text-[11px] text-[var(--text-muted)]" dir="ltr">{v.lead?.client_phone ?? v.phone}</p>}
                                                </div>
                                                {v.lead && <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-700">CRM</span>}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <p>{v.first_channel ?? '—'}</p>
                                            {v.first_utm_campaign && <p className="text-[10px] text-amber-700">{v.first_utm_campaign}</p>}
                                        </td>
                                        <td className="px-4 py-3">{t('visitors.activity', { sessions: v.sessions_count, pages: v.pageviews_count })}</td>
                                        <td className="px-4 py-3 text-[11px] text-[var(--text-muted)]">{formatDate(v.last_seen_at)}</td>
                                        <td className="px-4 py-3 text-end">
                                            <button type="button" onClick={() => setSelected(v)}
                                                className="inline-flex items-center gap-1 rounded-full border border-[var(--border-default)] px-2.5 py-1 text-[11px] font-semibold hover:bg-[var(--surface-secondary)]">
                                                <RouteIcon className="h-3 w-3" /> {t('visitors.view_journey')}
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>

            {(meta?.last_page ?? 1) > 1 && <Pagination currentPage={meta?.current_page ?? page} lastPage={meta?.last_page ?? 1} onPageChange={setPage} />}

            <Modal isOpen={selected !== null} onClose={() => setSelected(null)} title={t('visitors.journey_title')}
                subtitle={selected?.lead?.client_name ?? selected?.name ?? t('visitors.anonymous')} icon={RouteIcon} size="2xl"
                headerActions={selected?.lead ? (
                    <Link to={`/admin/leads?search=${encodeURIComponent(selected.lead.client_phone)}`} className="text-xs font-semibold text-[var(--tenant-primary)] underline">
                        {t('visitors.open_lead')}
                    </Link>
                ) : undefined}
                secondaryAction={{ label: t('common.close'), onClick: () => setSelected(null) }}>
                {journeyLoading || !journey ? (
                    <p className="py-8 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</p>
                ) : (
                    <div className="max-h-[65vh] overflow-y-auto pe-1"><VisitorJourney data={journey} /></div>
                )}
            </Modal>
        </div>
    );
};

/* ------------------------------------------------------------------ Settings */

const SettingsForm: React.FC = () => {
    const { t } = useTranslation('admin');
    const queryClient = useQueryClient();
    const [draft, setDraft] = useState<Dict | null>(null);
    const [lang, setLang] = useState<'ar' | 'en'>('ar');
    const [notice, setNotice] = useState<{ ok: boolean; text: string } | null>(null);

    const { data } = useQuery({
        queryKey: SETTINGS_KEY,
        queryFn: async (): Promise<SettingsPayload> => (await apiClient.get(`${BASE}/settings`)).data.data,
    });

    useEffect(() => {
        if (data && !draft) setDraft(structuredClone(data.settings));
    }, [data, draft]);

    const save = useMutation({
        mutationFn: async () => (await apiClient.put(`${BASE}/settings`, { settings: draft })).data.data as SettingsPayload,
        onSuccess: (payload) => {
            queryClient.setQueryData(SETTINGS_KEY, payload);
            setDraft(structuredClone(payload.settings));
            setNotice({ ok: true, text: t('visitors.saved') });
        },
        onError: (e) => setNotice({ ok: false, text: errorText(e) }),
    });

    if (!data || !draft) {
        return <div className="py-20 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</div>;
    }

    const set = (path: string, value: unknown) => {
        setDraft((current) => {
            const next = structuredClone(current ?? {});
            const keys = path.split('.');
            let node = next;
            keys.slice(0, -1).forEach((key) => { node[key] = node[key] ?? {}; node = node[key]; });
            node[keys[keys.length - 1]] = value;
            return next;
        });
        setNotice(null);
    };

    return (
        <div className="space-y-5">
            <Card>
                <label className="flex items-start gap-3">
                    <input type="checkbox" className="mt-1" checked={!!draft.enabled} onChange={(e) => set('enabled', e.target.checked)} />
                    <span>
                        <span className="block text-sm font-bold text-[var(--text-primary)]">{t('visitors.s_enabled')}</span>
                        <span className="block text-xs text-[var(--text-muted)]">{t('visitors.s_enabled_hint')}</span>
                    </span>
                </label>
            </Card>

            <Card title={t('visitors.s_mode')}>
                <div className="grid gap-3 md:grid-cols-3">
                    {data.modes.map((mode) => (
                        <label key={mode} className={`cursor-pointer rounded-xl border p-3 ${draft.consent_mode === mode ? 'border-[var(--tenant-primary)] bg-[var(--tenant-primary)]/5' : 'border-[var(--border-default)]'}`}>
                            <span className="flex items-center gap-2 text-sm font-bold text-[var(--text-primary)]">
                                <input type="radio" name="consent_mode" checked={draft.consent_mode === mode} onChange={() => set('consent_mode', mode)} />
                                {t(`visitors.mode_${mode}`)}
                            </span>
                            <span className="mt-1 block text-xs text-[var(--text-muted)]">{t(`visitors.mode_${mode}_hint`)}</span>
                        </label>
                    ))}
                </div>
            </Card>

            <Card title={t('visitors.s_banner')}>
                <div className="grid gap-4 md:grid-cols-2">
                    <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                        {t('visitors.s_position')}
                        <select className={field} value={draft.banner.position} onChange={(e) => set('banner.position', e.target.value)}>
                            {data.positions.map((p) => <option key={p} value={p}>{t(`visitors.position_${p}`)}</option>)}
                        </select>
                    </label>
                    <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                        {t('visitors.s_color')}
                        <div className="flex gap-2">
                            <input type="color" value={draft.banner.primary_color} onChange={(e) => set('banner.primary_color', e.target.value)} className="h-9 w-12 rounded border border-[var(--border-default)]" />
                            <input className={field} dir="ltr" value={draft.banner.primary_color} onChange={(e) => set('banner.primary_color', e.target.value)} />
                        </div>
                    </label>
                    <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                        {t('visitors.s_policy_url')}
                        <input className={field} dir="ltr" value={draft.banner.policy_url ?? ''} onChange={(e) => set('banner.policy_url', e.target.value)} />
                    </label>
                    <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                        {t('visitors.s_policy_version')}
                        <input className={field} dir="ltr" value={draft.policy_version} onChange={(e) => set('policy_version', e.target.value)} />
                        <span className="block font-normal text-[var(--text-muted)]">{t('visitors.s_policy_version_hint')}</span>
                    </label>
                    <label className="flex items-center gap-2 text-xs font-semibold text-[var(--text-secondary)] md:col-span-2">
                        <input type="checkbox" checked={!!draft.banner.show_reopen_button} onChange={(e) => set('banner.show_reopen_button', e.target.checked)} />
                        {t('visitors.s_reopen')}
                    </label>
                </div>
            </Card>

            <Card title={t('visitors.s_texts')} action={
                <div className="inline-flex rounded-lg bg-[var(--surface-secondary)] p-0.5 text-xs font-semibold">
                    {(['ar', 'en'] as const).map((l) => (
                        <button key={l} type="button" onClick={() => setLang(l)} className={`rounded-md px-3 py-1 ${lang === l ? 'bg-[var(--surface-primary)] shadow-2xs' : 'text-[var(--text-muted)]'}`}>
                            {t(`visitors.lang_${l}`)}
                        </button>
                    ))}
                </div>
            }>
                <div className="grid gap-3 md:grid-cols-2" dir={lang === 'ar' ? 'rtl' : 'ltr'}>
                    {TEXT_FIELDS.map((key) => (
                        <label key={key} className={`space-y-1 text-xs font-semibold text-[var(--text-secondary)] ${LONG_FIELDS.has(key) ? 'md:col-span-2' : ''}`}>
                            {t(`visitors.field.${key}`)}
                            {LONG_FIELDS.has(key) ? (
                                <textarea rows={2} className={field} value={draft.banner[lang]?.[key] ?? ''} onChange={(e) => set(`banner.${lang}.${key}`, e.target.value)} maxLength={500} />
                            ) : (
                                <input className={field} value={draft.banner[lang]?.[key] ?? ''} onChange={(e) => set(`banner.${lang}.${key}`, e.target.value)} maxLength={500} />
                            )}
                        </label>
                    ))}
                </div>
            </Card>

            <Card title={t('visitors.s_tracking')}>
                <div className="grid gap-4 md:grid-cols-2">
                    <div className="space-y-2">
                        <label className="flex items-center gap-2 text-xs font-semibold text-[var(--text-secondary)]">
                            <input type="checkbox" checked={!!draft.tracking.page_views} onChange={(e) => set('tracking.page_views', e.target.checked)} />
                            {t('visitors.s_page_views')}
                        </label>
                        <label className="flex items-center gap-2 text-xs font-semibold text-[var(--text-secondary)]">
                            <input type="checkbox" checked={!!draft.tracking.clicks} onChange={(e) => set('tracking.clicks', e.target.checked)} />
                            {t('visitors.s_clicks')}
                        </label>
                        <label className="block space-y-1 pt-2 text-xs font-semibold text-[var(--text-secondary)]">
                            {t('visitors.s_retention')}
                            <input type="number" min={7} max={1095} className={field} value={draft.retention_days} onChange={(e) => set('retention_days', Number(e.target.value))} />
                            <span className="block font-normal text-[var(--text-muted)]">{t('visitors.s_retention_hint')}</span>
                        </label>
                    </div>
                    <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                        {t('visitors.s_exclude')}
                        <textarea rows={5} dir="ltr" className={field} value={(draft.tracking.exclude_paths ?? []).join('\n')}
                            onChange={(e) => set('tracking.exclude_paths', e.target.value.split('\n').map((p) => p.trim()).filter(Boolean))} />
                        <span className="block font-normal text-[var(--text-muted)]">{t('visitors.s_exclude_hint')}</span>
                    </label>
                </div>
            </Card>

            <div className="flex items-center justify-end gap-3">
                {notice && <span className={`text-xs font-semibold ${notice.ok ? 'text-emerald-700' : 'text-rose-700'}`}>{notice.text}</span>}
                <Button onClick={() => save.mutate()} loading={save.isPending}><Save className="me-1 h-4 w-4" /> {t('visitors.save')}</Button>
            </div>
        </div>
    );
};

/* ------------------------------------------------------------------ Integration */

const CodeBlock: React.FC<{ code: string }> = ({ code }) => {
    const { t } = useTranslation('admin');
    const [copied, setCopied] = useState(false);
    return (
        <div className="relative" dir="ltr">
            <pre className="overflow-x-auto rounded-xl bg-slate-900 p-4 text-[12px] leading-relaxed text-slate-100"><code>{code}</code></pre>
            <button type="button" onClick={() => { navigator.clipboard?.writeText(code); setCopied(true); setTimeout(() => setCopied(false), 1500); }}
                className="absolute end-2 top-2 inline-flex items-center gap-1 rounded-md bg-white/10 px-2 py-1 text-[10px] font-semibold text-white hover:bg-white/20">
                <Copy className="h-3 w-3" /> {copied ? t('visitors.copied') : t('visitors.copy')}
            </button>
        </div>
    );
};

const Integration: React.FC = () => {
    const { t } = useTranslation('admin');
    const { data } = useQuery({
        queryKey: SETTINGS_KEY,
        queryFn: async (): Promise<SettingsPayload> => (await apiClient.get(`${BASE}/settings`)).data.data,
    });

    const sections: { title: string; text?: string; code?: string }[] = [
        { title: t('visitors.int_auto_title'), text: t('visitors.int_auto_text') },
        { title: t('visitors.int_leads_title'), text: t('visitors.int_leads_text'), code: `// axios (frontend on another domain only)\nhttp.interceptors.request.use((config) => {\n  const id = window.Sitekit?.visitorId?.()\n  if (id) config.headers['X-Sitekit-Visitor'] = id\n  return config\n})` },
        { title: t('visitors.int_track_title'), code: `window.Sitekit?.track('car_view', { name: 'Camry 2025', slug: 'camry-2025' })\nwindow.Sitekit?.track('calculator', { name: 'Al Rajhi', months: 60 })\nwindow.Sitekit?.identify({ name: 'Saad', phone: '05xxxxxxxx' })` },
        { title: t('visitors.int_attrs_title'), code: `<button data-sk-track="test_drive" data-sk-name="Camry 2025" data-sk-branch="riyadh">\n  Book a test drive\n</button>` },
        { title: t('visitors.int_consent_title'), code: `<a href="#" onclick="window.Sitekit?.consent.open(); return false">Cookie settings</a>\n\n// react to consent changes\nwindow.Sitekit?.consent.on(({ analytics, marketing }) => { /* ... */ })` },
        {
            title: t('visitors.int_external_title'),
            text: t('visitors.int_external_text'),
            code: data ? `<script>\n  // window.__SK_TRACKING__ = (await fetch('${data.integration.config_url}').then(r => r.json())).data\n</script>\n<script src="${data.integration.core_script}"></script>\n<script src="${data.integration.tracking_script}" defer></script>` : undefined,
        },
    ];

    return (
        <div className="space-y-4">
            {sections.map((s) => (
                <Card key={s.title} title={s.title}>
                    <div className="space-y-3">
                        {s.text && <p className="text-sm leading-relaxed text-[var(--text-secondary)]">{s.text}</p>}
                        {s.code && <CodeBlock code={s.code} />}
                    </div>
                </Card>
            ))}
        </div>
    );
};

/* ------------------------------------------------------------------ Page */

const TABS = [
    { id: 'overview', icon: BarChart3, adminOnly: false },
    { id: 'visitors', icon: Users, adminOnly: false },
    { id: 'settings', icon: Settings2, adminOnly: true },
    { id: 'integration', icon: Code2, adminOnly: true },
] as const;

type TabId = (typeof TABS)[number]['id'];

export const VisitorTrackingPage: React.FC = () => {
    const { t } = useTranslation('admin');
    const { user, hasRole } = useAuth();
    const isAdmin = user?.role === 'admin' || hasRole('admin');
    const tabs = useMemo(() => TABS.filter((tab) => isAdmin || !tab.adminOnly), [isAdmin]);
    const [tab, setTab] = useState<TabId>('overview');

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-amber-100 text-amber-600">
                    <Cookie className="h-5 w-5" />
                </div>
                <div>
                    <h1 className="text-xl font-bold text-[var(--text-primary)]">{t('visitors.title')}</h1>
                    <p className="mt-0.5 text-xs text-[var(--text-secondary)]">{t('visitors.subtitle')}</p>
                </div>
            </div>

            <div className="flex gap-1.5 overflow-x-auto border-b border-[var(--border-default)]">
                {tabs.map(({ id, icon: Icon }) => (
                    <button key={id} type="button" onClick={() => setTab(id)}
                        className={`-mb-px inline-flex items-center gap-1.5 whitespace-nowrap border-b-2 px-3 py-2 text-xs font-semibold ${tab === id ? 'border-[var(--tenant-primary)] text-[var(--tenant-primary)]' : 'border-transparent text-[var(--text-muted)] hover:text-[var(--text-primary)]'}`}>
                        <Icon className="h-3.5 w-3.5" /> {t(`visitors.tab_${id}`)}
                    </button>
                ))}
            </div>

            {tab === 'overview' && <Overview />}
            {tab === 'visitors' && <VisitorsList />}
            {tab === 'settings' && isAdmin && <SettingsForm />}
            {tab === 'integration' && isAdmin && <Integration />}
        </div>
    );
};
