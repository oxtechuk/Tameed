import React, { useMemo, useState } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';
import { BarChart3, Code2, Images, Search, Settings2, Smartphone, Star, UserRound, Users } from 'lucide-react';
import { apiClient } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { Card } from '../../shared/components/ui/Card';
import { Modal } from '../../shared/components/ui/Modal';
import { Pagination } from '../../shared/components/ui/Pagination';
import { useDebouncedValue } from '../../shared/hooks/useDebouncedValue';
import { ReportChartCard } from '../components/reports/ReportCharts';
import { ReportTable } from '../components/reports/ReportTable';
import { formatValue, type ReportChart, type ReportTableData, type ValueFormat } from '../components/reports/types';
import { BannersManager } from '../components/mobile-app/BannersManager';
import { FeaturedManager } from '../components/mobile-app/FeaturedManager';
import { MobileSettingsForm } from '../components/mobile-app/MobileSettingsForm';
import { MobileIntegration } from '../components/mobile-app/MobileIntegration';
import { MOBILE_BASE, errorText, useMobileDate, type Dict } from '../components/mobile-app/shared';

interface Stats {
    range: { from: string; to: string };
    totals: Record<string, number | null>;
    daily: { day: string; sessions: number; devices: number; new_customers: number }[];
    platforms: { platform: string; devices: number; sessions: number }[];
    app_versions: { app_version: string; devices: number; sessions: number }[];
    top_screens: { screen: string; views: number; devices: number }[];
    top_cars: { car_id: number; name: string; views: number; devices: number; favorites: number; bookings: number }[];
    top_searches: { query: string; count: number }[];
    events: { type: string; count: number; devices: number }[];
    banners: { id: number; title: string; type: string; placement: string; views: number; clicks: number; ctr: number | null }[];
    favorites: { car_id: number; name: string; customers: number }[];
}

interface CustomerRow {
    id: number;
    name: string | null;
    phone: string;
    email: string | null;
    status: 'active' | 'blocked';
    lead_id: number | null;
    platform: string | null;
    devices_count: number;
    sessions_count: number;
    favorites_count: number;
    bookings_count: number;
    last_seen_at: string | null;
    created_at: string | null;
}

const table = (key: string, title: string, columns: { key: string; label: string; format?: ValueFormat }[], rows: Dict[]): ReportTableData => ({
    key,
    title,
    subtitle: null,
    columns: columns.map((column) => ({ ...column, format: column.format ?? 'text' })),
    rows,
});

const useDuration = () => {
    const { t } = useTranslation('admin');
    return (seconds: number): string => t('mobile.duration', { m: Math.floor(seconds / 60), s: seconds % 60 });
};

/* ------------------------------------------------------------------ Overview */

const Overview: React.FC = () => {
    const { t } = useTranslation('admin');
    const [days, setDays] = useState(30);
    const formatDuration = useDuration();

    const { data, isLoading } = useQuery({
        queryKey: ['admin', 'mobile-app', 'stats', days],
        queryFn: async (): Promise<Stats> => {
            const iso = (d: Date) => d.toISOString().slice(0, 10);
            return (await apiClient.get(`${MOBILE_BASE}/stats`, { params: { from: iso(new Date(Date.now() - (days - 1) * 864e5)), to: iso(new Date()) } })).data.data;
        },
        placeholderData: keepPreviousData,
    });

    if (isLoading || !data) {
        return <div className="py-20 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</div>;
    }

    const k = data.totals;
    const kpis: { label: string; value: string; hint?: string }[] = [
        { label: t('mobile.kpi_customers_total'), value: formatValue(k.customers_total), hint: t('mobile.kpi_new', { count: Number(k.new_customers ?? 0) }) },
        { label: t('mobile.kpi_active_customers'), value: formatValue(k.active_customers) },
        { label: t('mobile.kpi_installs'), value: formatValue(k.installs_total), hint: t('mobile.kpi_new', { count: Number(k.new_devices ?? 0) }) },
        { label: t('mobile.kpi_active_devices'), value: formatValue(k.active_devices), hint: `${t('mobile.kpi_returning')}: ${formatValue(k.returning_rate, 'percent')}` },
        { label: t('mobile.kpi_sessions'), value: formatValue(k.sessions), hint: `${t('mobile.kpi_screens_per_session')}: ${formatValue(k.screens_per_session)}` },
        { label: t('mobile.kpi_avg_duration'), value: formatDuration(Number(k.avg_duration ?? 0)) },
        { label: 'DAU / MAU', value: `${formatValue(k.dau)} / ${formatValue(k.mau)}`, hint: `${t('mobile.kpi_stickiness')}: ${formatValue(k.stickiness, 'percent')}` },
        { label: t('mobile.kpi_bookings'), value: formatValue(k.bookings), hint: `${t('mobile.kpi_conversion')}: ${formatValue(k.conversion_rate, 'percent')}` },
    ];

    const daily: ReportChart = {
        key: 'daily',
        title: t('mobile.daily_title'),
        type: 'line',
        format: 'number',
        series: [
            { key: 'sessions', label: t('mobile.kpi_sessions') },
            { key: 'devices', label: t('mobile.kpi_active_devices') },
            { key: 'new_customers', label: t('mobile.new_customers') },
        ],
        points: data.daily.map((d) => ({ label: d.day, values: { sessions: d.sessions, devices: d.devices, new_customers: d.new_customers } })),
    };

    const platformTotal = Math.max(1, data.platforms.reduce((sum, p) => sum + p.devices, 0));
    const platformColors: Record<string, string> = { ios: 'bg-slate-800', android: 'bg-emerald-500', web: 'bg-sky-500' };

    return (
        <div className="space-y-5">
            <div className="flex justify-end">
                <div className="inline-flex rounded-xl bg-[var(--surface-secondary)] p-1 text-xs font-semibold">
                    {[7, 30, 90].map((d) => (
                        <button key={d} type="button" onClick={() => setDays(d)}
                            className={`rounded-lg px-3 py-1 ${days === d ? 'bg-[var(--surface-primary)] text-[var(--text-primary)] shadow-2xs' : 'text-[var(--text-muted)]'}`}>
                            {t(`mobile.range_${d}`)}
                        </button>
                    ))}
                </div>
            </div>

            <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                {kpis.map((kpi) => (
                    <div key={kpi.label} className="rounded-[var(--radius-lg)] border border-[var(--border-default)] bg-[var(--surface-primary)] p-4 shadow-[var(--shadow-xs)]">
                        <p className="text-[11px] font-semibold text-[var(--text-muted)]">{kpi.label}</p>
                        <p className="mt-1 text-xl font-bold text-[var(--text-primary)]">{kpi.value}</p>
                        {kpi.hint && <p className="mt-0.5 text-[10px] text-[var(--text-muted)]">{kpi.hint}</p>}
                    </div>
                ))}
            </div>

            <div className="grid gap-5 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    {data.daily.length > 0 ? <ReportChartCard chart={daily} /> : (
                        <Card title={t('mobile.daily_title')}><p className="py-10 text-center text-xs text-[var(--text-muted)]">{t('mobile.no_data')}</p></Card>
                    )}
                </div>
                <Card title={t('mobile.platforms_title')}>
                    {data.platforms.length === 0 ? (
                        <p className="py-6 text-center text-xs text-[var(--text-muted)]">{t('mobile.no_data')}</p>
                    ) : (
                        <div className="space-y-4">
                            <div className="flex h-3 overflow-hidden rounded-full bg-[var(--surface-secondary)]">
                                {data.platforms.map((p) => <div key={p.platform} className={platformColors[p.platform] ?? 'bg-amber-400'} style={{ width: `${(p.devices / platformTotal) * 100}%` }} />)}
                            </div>
                            <ul className="space-y-1.5 text-xs">
                                {data.platforms.map((p) => (
                                    <li key={p.platform} className="flex items-center justify-between">
                                        <span className="flex items-center gap-2"><span className={`h-2.5 w-2.5 rounded-full ${platformColors[p.platform] ?? 'bg-amber-400'}`} />{t(`mobile.platforms.${p.platform}`, { defaultValue: p.platform })}</span>
                                        <span className="font-bold">{formatValue(p.devices)} <span className="font-normal text-[var(--text-muted)]">({Math.round((p.devices / platformTotal) * 100)}%)</span></span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </Card>
            </div>

            <div className="grid gap-5 lg:grid-cols-2">
                <ReportTable table={table('cars', t('mobile.top_cars_title'), [
                    { key: 'name', label: t('mobile.col_car') },
                    { key: 'views', label: t('mobile.col_views'), format: 'number' },
                    { key: 'devices', label: t('mobile.col_users'), format: 'number' },
                    { key: 'favorites', label: t('mobile.col_favorites'), format: 'number' },
                    { key: 'bookings', label: t('mobile.col_bookings'), format: 'number' },
                ], data.top_cars)} />
                <ReportTable table={table('screens', t('mobile.top_screens_title'), [
                    { key: 'screen', label: t('mobile.col_screen') },
                    { key: 'views', label: t('mobile.col_views'), format: 'number' },
                    { key: 'devices', label: t('mobile.col_users'), format: 'number' },
                ], data.top_screens)} />
                <ReportTable table={table('banners', t('mobile.banners_perf_title'), [
                    { key: 'title', label: t('mobile.col_banner') },
                    { key: 'views', label: t('mobile.col_views'), format: 'number' },
                    { key: 'clicks', label: t('mobile.col_clicks'), format: 'number' },
                    { key: 'ctr', label: 'CTR', format: 'percent' },
                ], data.banners)} />
                <ReportTable table={table('searches', t('mobile.top_searches_title'), [
                    { key: 'query', label: t('mobile.col_query') },
                    { key: 'count', label: t('mobile.col_count'), format: 'number' },
                ], data.top_searches)} />
                <ReportTable table={table('events', t('mobile.events_title'), [
                    { key: 'type', label: t('mobile.col_event') },
                    { key: 'count', label: t('mobile.col_count'), format: 'number' },
                    { key: 'devices', label: t('mobile.col_users'), format: 'number' },
                ], data.events.map((e) => ({ ...e, type: t(`mobile.event_types.${e.type}`, { defaultValue: e.type }) })))} />
                <ReportTable table={table('favorites', t('mobile.favorites_title'), [
                    { key: 'name', label: t('mobile.col_car') },
                    { key: 'customers', label: t('mobile.col_customers'), format: 'number' },
                ], data.favorites)} />
                <ReportTable table={table('versions', t('mobile.versions_title'), [
                    { key: 'app_version', label: t('mobile.col_version') },
                    { key: 'devices', label: t('mobile.col_devices'), format: 'number' },
                    { key: 'sessions', label: t('mobile.kpi_sessions'), format: 'number' },
                ], data.app_versions)} />
            </div>
        </div>
    );
};

/* ------------------------------------------------------------------ Customers */

const CustomerProfile: React.FC<{ id: number | null; isAdmin: boolean; onClose: () => void }> = ({ id, isAdmin, onClose }) => {
    const { t } = useTranslation('admin');
    const queryClient = useQueryClient();
    const formatDate = useMobileDate();
    const formatDuration = useDuration();
    const [error, setError] = useState<string | null>(null);

    const { data, isLoading } = useQuery({
        queryKey: ['admin', 'mobile-app', 'customer', id],
        queryFn: async (): Promise<Dict> => (await apiClient.get(`${MOBILE_BASE}/customers/${id}`)).data.data,
        enabled: id !== null,
    });

    const toggleStatus = useMutation({
        mutationFn: async (status: string) => apiClient.put(`${MOBILE_BASE}/customers/${id}`, { status }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['admin', 'mobile-app', 'customer', id] });
            queryClient.invalidateQueries({ queryKey: ['admin', 'mobile-app', 'customers'] });
        },
        onError: (e) => setError(errorText(e)),
    });

    const customer = data?.customer;
    const blocked = customer?.status === 'blocked';

    return (
        <Modal isOpen={id !== null} onClose={onClose} size="2xl" icon={UserRound}
            title={customer?.name || customer?.phone || t('mobile.customer')} subtitle={customer?.phone}
            headerActions={customer?.lead ? (
                <Link to={`/admin/leads?search=${encodeURIComponent(customer.lead.client_phone)}`} className="text-xs font-semibold text-[var(--tenant-primary)] underline">{t('mobile.open_lead')}</Link>
            ) : undefined}
            primaryAction={isAdmin && customer ? {
                label: blocked ? t('mobile.unblock') : t('mobile.block'),
                variant: blocked ? 'primary' : 'danger',
                loading: toggleStatus.isPending,
                onClick: () => toggleStatus.mutate(blocked ? 'active' : 'blocked'),
            } : undefined}
            secondaryAction={{ label: t('common.close'), onClick: onClose }}>
            {isLoading || !data ? (
                <p className="py-8 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</p>
            ) : (
                <div className="max-h-[65vh] space-y-5 overflow-y-auto pe-1">
                    {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        {[
                            { label: t('mobile.kpi_sessions'), value: data.totals.sessions },
                            { label: t('mobile.time_in_app'), value: formatDuration(data.totals.duration_seconds) },
                            { label: t('mobile.col_favorites'), value: data.totals.favorites },
                            { label: t('mobile.col_bookings'), value: data.totals.bookings },
                        ].map((card) => (
                            <div key={card.label} className="rounded-xl border border-[var(--border-default)] bg-[var(--surface-secondary)] p-3">
                                <p className="text-[10px] font-semibold text-[var(--text-muted)]">{card.label}</p>
                                <p className="mt-0.5 text-sm font-bold text-[var(--text-primary)]">{card.value}</p>
                            </div>
                        ))}
                    </div>

                    <div className="grid gap-4 md:grid-cols-2 text-xs">
                        <div className="space-y-1">
                            <p className="font-bold text-[var(--text-primary)]">{t('mobile.profile')}</p>
                            <p>{t('mobile.registered_at')}: {formatDate(customer.created_at)}</p>
                            <p>{t('mobile.col_last_seen')}: {formatDate(customer.last_seen_at)}</p>
                            {customer.email && <p dir="ltr" className="text-end">{customer.email}</p>}
                            <p>{t('mobile.status')}: <span className={blocked ? 'font-bold text-rose-600' : 'font-bold text-emerald-700'}>{t(`mobile.status_${customer.status}`)}</span></p>
                        </div>
                        <div className="space-y-1">
                            <p className="font-bold text-[var(--text-primary)]">{t('mobile.devices_title')}</p>
                            {data.devices.map((device: Dict) => (
                                <p key={device.id} className="flex items-center gap-1.5">
                                    <Smartphone className="h-3 w-3" />
                                    {[t(`mobile.platforms.${device.platform}`, { defaultValue: device.platform ?? '—' }), device.model, device.os_version, device.app_version && `v${device.app_version}`].filter(Boolean).join(' · ')}
                                    {device.push_enabled && <span className="rounded bg-emerald-100 px-1 text-[10px] text-emerald-700">push</span>}
                                </p>
                            ))}
                        </div>
                    </div>

                    {data.favorites.length > 0 && (
                        <div>
                            <p className="mb-1.5 text-xs font-bold text-[var(--text-primary)]">{t('mobile.col_favorites')}</p>
                            <div className="flex flex-wrap gap-1.5">
                                {data.favorites.map((car: Dict) => <span key={car.id} className="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">{car.name}</span>)}
                            </div>
                        </div>
                    )}

                    {data.bookings.length > 0 && (
                        <div>
                            <p className="mb-1.5 text-xs font-bold text-[var(--text-primary)]">{t('mobile.col_bookings')}</p>
                            <ul className="space-y-1 text-xs">
                                {data.bookings.map((booking: Dict) => (
                                    <li key={booking.id} className="flex items-center justify-between rounded-lg bg-[var(--surface-secondary)] px-2.5 py-1.5">
                                        <span>#{booking.id} · {booking.car ?? '—'}</span>
                                        <span className="text-[var(--text-muted)]">{booking.status_label} · {formatDate(booking.created_at, false)}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <div>
                        <p className="mb-1.5 text-xs font-bold text-[var(--text-primary)]">{t('mobile.activity_title')}</p>
                        {data.events.length === 0 ? <p className="text-xs text-[var(--text-muted)]">{t('mobile.no_data')}</p> : (
                            <ol className="space-y-1 border-s border-[var(--border-default)] ps-3 text-xs">
                                {data.events.map((event: Dict) => (
                                    <li key={event.id} className="flex items-start justify-between gap-2">
                                        <span>
                                            <span className="font-semibold text-[var(--text-primary)]">{t(`mobile.event_types.${event.type}`, { defaultValue: event.type })}</span>
                                            {(event.car || event.name || event.screen) && <span className="text-[var(--text-secondary)]"> · {event.car ?? event.name ?? event.screen}</span>}
                                        </span>
                                        <time className="shrink-0 text-[10px] text-[var(--text-muted)]">{formatDate(event.created_at)}</time>
                                    </li>
                                ))}
                            </ol>
                        )}
                    </div>
                </div>
            )}
        </Modal>
    );
};

const CustomersList: React.FC<{ isAdmin: boolean }> = ({ isAdmin }) => {
    const { t } = useTranslation('admin');
    const formatDate = useMobileDate();
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const [selected, setSelected] = useState<number | null>(null);
    const debouncedSearch = useDebouncedValue(search, 300);

    const { data, isLoading } = useQuery({
        queryKey: ['admin', 'mobile-app', 'customers', { page, search: debouncedSearch, status }],
        queryFn: async () => (await apiClient.get(`${MOBILE_BASE}/customers`, { params: { page, search: debouncedSearch || undefined, status: status || undefined } })).data,
        placeholderData: keepPreviousData,
    });

    const customers: CustomerRow[] = data?.data ?? [];
    const meta = data?.meta;

    return (
        <div className="space-y-4">
            <div className="flex flex-col gap-3 rounded-[var(--radius-lg)] border border-[var(--border-default)] bg-[var(--surface-primary)] p-4 sm:flex-row sm:items-center sm:justify-between">
                <div className="relative w-full sm:w-80">
                    <Search className="absolute start-3 top-2.5 h-4 w-4 text-[var(--text-muted)]" />
                    <input value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} placeholder={t('mobile.search_customers_ph')}
                        className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] py-1.5 ps-9 pe-3 text-xs focus:border-[var(--tenant-primary)] focus:outline-hidden" />
                </div>
                <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}
                    className="rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-1.5 text-xs">
                    <option value="">{t('mobile.all_statuses')}</option>
                    <option value="active">{t('mobile.status_active')}</option>
                    <option value="blocked">{t('mobile.status_blocked')}</option>
                </select>
            </div>

            <Card padding="none">
                {isLoading ? (
                    <div className="py-16 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</div>
                ) : customers.length === 0 ? (
                    <div className="py-16 text-center text-xs text-[var(--text-muted)]">{t('mobile.no_customers')}</div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs">
                            <thead className="border-b border-[var(--border-default)] bg-[var(--surface-secondary)] font-semibold text-[var(--text-secondary)]">
                                <tr>
                                    <th className="px-4 py-3 text-start">{t('mobile.customer')}</th>
                                    <th className="px-4 py-3 text-start">{t('mobile.col_device')}</th>
                                    <th className="px-4 py-3 text-start">{t('mobile.kpi_sessions')}</th>
                                    <th className="px-4 py-3 text-start">{t('mobile.col_favorites')}</th>
                                    <th className="px-4 py-3 text-start">{t('mobile.col_bookings')}</th>
                                    <th className="px-4 py-3 text-start">{t('mobile.col_last_seen')}</th>
                                    <th className="px-4 py-3" />
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[var(--border-default)] text-[var(--text-secondary)]">
                                {customers.map((customer) => (
                                    <tr key={customer.id} className="hover:bg-[var(--surface-secondary)]/50">
                                        <td className="px-4 py-3">
                                            <div className="flex items-center gap-2">
                                                <div>
                                                    <p className="font-semibold text-[var(--text-primary)]">{customer.name || t('mobile.no_name')}</p>
                                                    <p className="text-[11px] text-[var(--text-muted)]" dir="ltr">{customer.phone}</p>
                                                </div>
                                                {customer.lead_id && <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-700">CRM</span>}
                                                {customer.status === 'blocked' && <span className="rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-bold text-rose-700">{t('mobile.status_blocked')}</span>}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">{customer.platform ? t(`mobile.platforms.${customer.platform}`, { defaultValue: customer.platform }) : '—'}</td>
                                        <td className="px-4 py-3">{customer.sessions_count}</td>
                                        <td className="px-4 py-3">{customer.favorites_count}</td>
                                        <td className="px-4 py-3">{customer.bookings_count}</td>
                                        <td className="px-4 py-3 text-[11px] text-[var(--text-muted)]">{formatDate(customer.last_seen_at)}</td>
                                        <td className="px-4 py-3 text-end">
                                            <button type="button" onClick={() => setSelected(customer.id)}
                                                className="inline-flex items-center gap-1 rounded-full border border-[var(--border-default)] px-2.5 py-1 text-[11px] font-semibold hover:bg-[var(--surface-secondary)]">
                                                <UserRound className="h-3 w-3" /> {t('mobile.view_profile')}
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

            <CustomerProfile id={selected} isAdmin={isAdmin} onClose={() => setSelected(null)} />
        </div>
    );
};

/* ------------------------------------------------------------------ Page */

const TABS = [
    { id: 'overview', icon: BarChart3, adminOnly: false },
    { id: 'customers', icon: Users, adminOnly: false },
    { id: 'banners', icon: Images, adminOnly: false },
    { id: 'featured', icon: Star, adminOnly: false },
    { id: 'settings', icon: Settings2, adminOnly: true },
    { id: 'integration', icon: Code2, adminOnly: true },
] as const;

type TabId = (typeof TABS)[number]['id'];

export const MobileAppPage: React.FC = () => {
    const { t } = useTranslation('admin');
    const { user, hasRole } = useAuth();
    const isAdmin = user?.role === 'admin' || hasRole('admin');
    const tabs = useMemo(() => TABS.filter((tab) => isAdmin || !tab.adminOnly), [isAdmin]);
    const [tab, setTab] = useState<TabId>('overview');

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-violet-100 text-violet-600">
                    <Smartphone className="h-5 w-5" />
                </div>
                <div>
                    <h1 className="flex items-center gap-2 text-xl font-bold text-[var(--text-primary)]">
                        {t('mobile.title')}
                        <span className="rounded-full bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-700">Enterprise</span>
                    </h1>
                    <p className="mt-0.5 text-xs text-[var(--text-secondary)]">{t('mobile.subtitle')}</p>
                </div>
            </div>

            <div className="flex gap-1.5 overflow-x-auto border-b border-[var(--border-default)]">
                {tabs.map(({ id, icon: Icon }) => (
                    <button key={id} type="button" onClick={() => setTab(id)}
                        className={`-mb-px inline-flex items-center gap-1.5 whitespace-nowrap border-b-2 px-3 py-2 text-xs font-semibold ${tab === id ? 'border-[var(--tenant-primary)] text-[var(--tenant-primary)]' : 'border-transparent text-[var(--text-muted)] hover:text-[var(--text-primary)]'}`}>
                        <Icon className="h-3.5 w-3.5" /> {t(`mobile.tab_${id}`)}
                    </button>
                ))}
            </div>

            {tab === 'overview' && <Overview />}
            {tab === 'customers' && <CustomersList isAdmin={isAdmin} />}
            {tab === 'banners' && <BannersManager />}
            {tab === 'featured' && <FeaturedManager />}
            {tab === 'settings' && isAdmin && <MobileSettingsForm />}
            {tab === 'integration' && isAdmin && <MobileIntegration />}
        </div>
    );
};
