import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Navigate } from 'react-router-dom';
import {
    Activity,
    AlertTriangle,
    Ban,
    CheckCircle2,
    Clock,
    Eye,
    LogIn,
    LogOut,
    Plus,
    RefreshCw,
    Search,
    ShieldAlert,
    ShieldCheck,
    Trash2,
    UserCheck,
} from 'lucide-react';
import { apiClient } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { Card } from '../components/ui/Card';
import { Button } from '../components/ui/Button';
import { Modal, Pagination, useConfirm } from '../../shared/components/ui';
import { useDebouncedValue } from '../../shared/hooks/useDebouncedValue';

interface ActivityItem {
    id: number;
    log_name: string;
    description: string;
    subject_type: string | null;
    subject_id: number | null;
    event: string | null;
    causer_type: string | null;
    causer_id: number | null;
    causer?: {
        id: number;
        name: string;
        username?: string;
        role?: string;
    } | null;
    properties?: {
        ip?: string;
        user_agent?: string;
        username?: string;
        attempts?: number;
        old?: Record<string, any>;
        attributes?: Record<string, any>;
        [key: string]: any;
    };
    created_at: string;
}

interface BlockedIpItem {
    id: number;
    ip_address: string;
    reason: string | null;
    blocked_by: number | null;
    blocker?: { id: number; name: string; username: string } | null;
    attempts_count: number;
    expires_at: string | null;
    created_at: string;
}

export const LogsPage: React.FC = () => {
    const { t, i18n } = useTranslation('admin');
    const { hasRole } = useAuth();
    const isAdmin = hasRole('admin');
    const queryClient = useQueryClient();
    const { confirm, ConfirmDialogComponent } = useConfirm();

    const [activeTab, setActiveTab] = useState<'activity' | 'blocked'>('activity');
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState('');
    const debouncedSearch = useDebouncedValue(search, 300);
    const [logName, setLogName] = useState('');
    const [eventFilter, setEventFilter] = useState('');
    const [causerId, setCauserId] = useState('');
    const [dateFrom, setDateFrom] = useState('');
    const [dateTo, setDateTo] = useState('');
    const [selectedLog, setSelectedLog] = useState<ActivityItem | null>(null);

    // Block IP modal state
    const [isBlockModalOpen, setIsBlockModalOpen] = useState(false);
    const [blockIpValue, setBlockIpValue] = useState('');
    const [blockReason, setBlockReason] = useState('');
    const [blockDuration, setBlockDuration] = useState<string>('60');

    if (!isAdmin) {
        return <Navigate to="/admin" replace />;
    }

    const { data: logsPayload, isLoading: logsLoading, refetch: refetchLogs } = useQuery({
        queryKey: ['admin', 'logs', page, debouncedSearch, logName, eventFilter, causerId, dateFrom, dateTo],
        queryFn: async () => {
            const res = await apiClient.get('/logs', {
                params: {
                    page,
                    search: debouncedSearch || undefined,
                    log_name: logName || undefined,
                    event: eventFilter || undefined,
                    causer_id: causerId || undefined,
                    date_from: dateFrom || undefined,
                    date_to: dateTo || undefined,
                },
            });
            return res.data?.data;
        },
    });

    const { data: blockedIps = [], isLoading: blockedLoading } = useQuery<BlockedIpItem[]>({
        queryKey: ['admin', 'blocked-ips'],
        queryFn: async () => {
            const res = await apiClient.get('/logs/blocked-ips');
            return res.data?.data || [];
        },
    });

    const blockMutation = useMutation({
        mutationFn: async () => {
            return apiClient.post('/logs/blocked-ips', {
                ip_address: blockIpValue.trim(),
                reason: blockReason.trim() || undefined,
                duration_minutes: blockDuration === 'permanent' ? null : Number(blockDuration),
            });
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['admin', 'blocked-ips'] });
            queryClient.invalidateQueries({ queryKey: ['admin', 'logs'] });
            setIsBlockModalOpen(false);
            setBlockIpValue('');
            setBlockReason('');
        },
        onError: (err: any) => {
            alert(err?.response?.data?.message || t('logs.block_error'));
        },
    });

    const unblockMutation = useMutation({
        mutationFn: (id: number) => apiClient.delete(`/logs/blocked-ips/${id}`),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['admin', 'blocked-ips'] });
            queryClient.invalidateQueries({ queryKey: ['admin', 'logs'] });
        },
    });

    const logs: ActivityItem[] = logsPayload?.logs || [];
    const meta = logsPayload?.meta || { current_page: 1, last_page: 1, total: 0 };
    const stats = logsPayload?.stats || { today_logins: 0, today_failed: 0, active_blocked_ips: 0, today_actions: 0 };
    const employees: { id: number; name: string; username: string }[] = logsPayload?.employees || [];

    const formatDate = (iso: string | null) => {
        if (!iso) return '—';
        return new Date(iso).toLocaleString(i18n.language === 'ar' ? 'ar-EG' : 'en-US', {
            dateStyle: 'medium',
            timeStyle: 'short',
        });
    };

    const getEventBadge = (item: ActivityItem) => {
        const ev = item.event || item.log_name;
        switch (ev) {
            case 'login_success':
                return { label: t('logs.events.login_success'), cls: 'bg-emerald-50 text-emerald-700 border-emerald-200', Icon: LogIn };
            case 'login_failed':
                return { label: t('logs.events.login_failed'), cls: 'bg-rose-50 text-rose-700 border-rose-200', Icon: AlertTriangle };
            case 'logout':
                return { label: t('logs.events.logout'), cls: 'bg-slate-100 text-slate-600 border-slate-200', Icon: LogOut };
            case 'ip_auto_blocked':
            case 'ip_blocked':
                return { label: t('logs.events.ip_blocked'), cls: 'bg-red-50 text-red-700 border-red-200', Icon: Ban };
            case 'ip_unblocked':
                return { label: t('logs.events.ip_unblocked'), cls: 'bg-sky-50 text-sky-700 border-sky-200', Icon: ShieldCheck };
            case 'created':
                return { label: t('logs.events.created'), cls: 'bg-emerald-50 text-emerald-700 border-emerald-200', Icon: Plus };
            case 'updated':
                return { label: t('logs.events.updated'), cls: 'bg-amber-50 text-amber-700 border-amber-200', Icon: Activity };
            case 'deleted':
                return { label: t('logs.events.deleted'), cls: 'bg-rose-50 text-rose-700 border-rose-200', Icon: Trash2 };
            default:
                return { label: ev || 'event', cls: 'bg-slate-100 text-slate-700 border-slate-200', Icon: Activity };
        }
    };

    const getSubjectShort = (type: string | null, id: number | null) => {
        if (!type) return '—';
        const short = type.split('\\').pop() || type;
        return id ? `${short} #${id}` : short;
    };

    const handleUnblock = async (item: BlockedIpItem) => {
        const ok = await confirm({
            title: t('logs.unblock_confirm_title'),
            message: t('logs.unblock_confirm_msg', { ip: item.ip_address }),
            confirmText: t('logs.unblock_btn'),
            cancelText: t('common.cancel'),
            variant: 'warning',
        });
        if (ok) unblockMutation.mutate(item.id);
    };

    return (
        <div className="space-y-6">
            {ConfirmDialogComponent}

            {/* Header */}
            <div className="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-xs flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div className="flex items-center gap-3">
                    <div className="h-10 w-10 rounded-xl bg-slate-900 text-white flex items-center justify-center shrink-0">
                        <ShieldAlert className="h-5 w-5" />
                    </div>
                    <div>
                        <h1 className="text-base font-bold text-slate-900">{t('logs.title')}</h1>
                        <p className="text-xs text-slate-500 mt-0.5">{t('logs.subtitle')}</p>
                    </div>
                </div>

                <div className="flex items-center gap-2">
                    <div className="inline-flex rounded-xl bg-slate-100 p-1 text-xs font-semibold">
                        <button
                            type="button"
                            onClick={() => setActiveTab('activity')}
                            className={`px-3 py-1.5 rounded-lg transition-all cursor-pointer flex items-center gap-1.5 ${
                                activeTab === 'activity' ? 'bg-white text-slate-900 shadow-2xs' : 'text-slate-500 hover:text-slate-800'
                            }`}
                        >
                            <Activity className="h-3.5 w-3.5" />
                            <span>{t('logs.tab_activity')}</span>
                        </button>
                        <button
                            type="button"
                            onClick={() => setActiveTab('blocked')}
                            className={`px-3 py-1.5 rounded-lg transition-all cursor-pointer flex items-center gap-1.5 ${
                                activeTab === 'blocked' ? 'bg-white text-slate-900 shadow-2xs' : 'text-slate-500 hover:text-slate-800'
                            }`}
                        >
                            <Ban className="h-3.5 w-3.5 text-rose-500" />
                            <span>{t('logs.tab_blocked')} ({stats.active_blocked_ips})</span>
                        </button>
                    </div>

                    <button
                        type="button"
                        onClick={() => {
                            refetchLogs();
                            queryClient.invalidateQueries({ queryKey: ['admin', 'blocked-ips'] });
                        }}
                        className="p-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 cursor-pointer"
                        title={t('common.refresh')}
                    >
                        <RefreshCw className="h-4 w-4" />
                    </button>
                </div>
            </div>

            {/* Summary KPIs */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <div className="bg-white rounded-2xl border border-slate-200/80 p-4 flex items-center gap-3 shadow-2xs">
                    <div className="h-10 w-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
                        <UserCheck className="h-5 w-5" />
                    </div>
                    <div>
                        <p className="text-[11px] font-semibold text-slate-500">{t('logs.stat_today_logins')}</p>
                        <p className="text-lg font-bold text-slate-900">{stats.today_logins}</p>
                    </div>
                </div>
                <div className="bg-white rounded-2xl border border-slate-200/80 p-4 flex items-center gap-3 shadow-2xs">
                    <div className="h-10 w-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
                        <AlertTriangle className="h-5 w-5" />
                    </div>
                    <div>
                        <p className="text-[11px] font-semibold text-slate-500">{t('logs.stat_today_failed')}</p>
                        <p className="text-lg font-bold text-slate-900">{stats.today_failed}</p>
                    </div>
                </div>
                <div className="bg-white rounded-2xl border border-slate-200/80 p-4 flex items-center gap-3 shadow-2xs">
                    <div className="h-10 w-10 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center shrink-0">
                        <Ban className="h-5 w-5" />
                    </div>
                    <div>
                        <p className="text-[11px] font-semibold text-slate-500">{t('logs.stat_blocked_ips')}</p>
                        <p className="text-lg font-bold text-slate-900">{stats.active_blocked_ips}</p>
                    </div>
                </div>
                <div className="bg-white rounded-2xl border border-slate-200/80 p-4 flex items-center gap-3 shadow-2xs">
                    <div className="h-10 w-10 rounded-xl bg-sky-50 text-sky-600 flex items-center justify-center shrink-0">
                        <Activity className="h-5 w-5" />
                    </div>
                    <div>
                        <p className="text-[11px] font-semibold text-slate-500">{t('logs.stat_today_actions')}</p>
                        <p className="text-lg font-bold text-slate-900">{stats.today_actions}</p>
                    </div>
                </div>
            </div>

            {activeTab === 'activity' ? (
                <Card padding="none" className="overflow-hidden">
                    {/* Filters */}
                    <div className="p-4 border-b border-slate-100 bg-slate-50/60 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2.5">
                        <div className="relative lg:col-span-2">
                            <Search className="absolute start-3 top-2.5 h-3.5 w-3.5 text-slate-400" />
                            <input
                                type="text"
                                value={search}
                                onChange={(e) => { setSearch(e.target.value); setPage(1); }}
                                placeholder={t('logs.search_ph')}
                                className="w-full ps-8 pe-3 py-1.5 text-xs rounded-xl border border-slate-200 bg-white focus:outline-hidden focus:border-[var(--tenant-primary)]"
                            />
                        </div>

                        <select
                            value={causerId}
                            onChange={(e) => { setCauserId(e.target.value); setPage(1); }}
                            className="px-3 py-1.5 text-xs rounded-xl border border-slate-200 bg-white"
                        >
                            <option value="">{t('logs.all_employees')}</option>
                            {employees.map((emp) => (
                                <option key={emp.id} value={emp.id}>{emp.name} (@{emp.username})</option>
                            ))}
                        </select>

                        <select
                            value={logName}
                            onChange={(e) => { setLogName(e.target.value); setPage(1); }}
                            className="px-3 py-1.5 text-xs rounded-xl border border-slate-200 bg-white"
                        >
                            <option value="">{t('logs.all_categories')}</option>
                            <option value="auth">{t('logs.cat_auth')}</option>
                            <option value="security">{t('logs.cat_security')}</option>
                            <option value="default">{t('logs.cat_actions')}</option>
                        </select>

                        <select
                            value={eventFilter}
                            onChange={(e) => { setEventFilter(e.target.value); setPage(1); }}
                            className="px-3 py-1.5 text-xs rounded-xl border border-slate-200 bg-white"
                        >
                            <option value="">{t('logs.all_events')}</option>
                            <option value="login_success">{t('logs.events.login_success')}</option>
                            <option value="login_failed">{t('logs.events.login_failed')}</option>
                            <option value="logout">{t('logs.events.logout')}</option>
                            <option value="ip_auto_blocked">{t('logs.events.ip_blocked')}</option>
                            <option value="created">{t('logs.events.created')}</option>
                            <option value="updated">{t('logs.events.updated')}</option>
                            <option value="deleted">{t('logs.events.deleted')}</option>
                        </select>

                        <div className="flex items-center gap-1.5">
                            <input
                                type="date"
                                value={dateFrom}
                                onChange={(e) => { setDateFrom(e.target.value); setPage(1); }}
                                className="w-1/2 px-2 py-1.5 text-[11px] rounded-xl border border-slate-200 bg-white"
                            />
                            <input
                                type="date"
                                value={dateTo}
                                onChange={(e) => { setDateTo(e.target.value); setPage(1); }}
                                className="w-1/2 px-2 py-1.5 text-[11px] rounded-xl border border-slate-200 bg-white"
                            />
                        </div>
                    </div>

                    {/* Table */}
                    {logsLoading ? (
                        <div className="py-16 flex justify-center">
                            <div className="animate-spin rounded-full h-7 w-7 border-b-2 border-[var(--tenant-primary)]" />
                        </div>
                    ) : logs.length === 0 ? (
                        <div className="py-16 text-center text-xs text-slate-400">
                            {t('logs.empty')}
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs text-start">
                                <thead className="bg-slate-50 text-slate-500 border-b border-slate-200/70">
                                    <tr>
                                        <th className="py-3 px-4 text-start font-bold">{t('logs.col_time')}</th>
                                        <th className="py-3 px-4 text-start font-bold">{t('logs.col_employee')}</th>
                                        <th className="py-3 px-4 text-start font-bold">{t('logs.col_event')}</th>
                                        <th className="py-3 px-4 text-start font-bold">{t('logs.col_description')}</th>
                                        <th className="py-3 px-4 text-start font-bold">{t('logs.col_subject')}</th>
                                        <th className="py-3 px-4 text-start font-bold">IP</th>
                                        <th className="py-3 px-4 text-end font-bold">{t('logs.col_details')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {logs.map((item) => {
                                        const badge = getEventBadge(item);
                                        const BadgeIcon = badge.Icon;
                                        return (
                                            <tr key={item.id} className="hover:bg-slate-50/70 transition-colors">
                                                <td className="py-3 px-4 whitespace-nowrap text-slate-500">
                                                    <span className="inline-flex items-center gap-1">
                                                        <Clock className="h-3 w-3 opacity-60" />
                                                        {formatDate(item.created_at)}
                                                    </span>
                                                </td>
                                                <td className="py-3 px-4 font-semibold text-slate-800">
                                                    {item.causer ? (
                                                        <div>
                                                            <div>{item.causer.name}</div>
                                                            {item.causer.username && (
                                                                <div className="text-[10px] text-slate-400 font-mono">@{item.causer.username}</div>
                                                            )}
                                                        </div>
                                                    ) : (
                                                        <span className="text-slate-400 font-mono">
                                                            {item.properties?.username ? `@${item.properties.username}` : t('logs.system_guest')}
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="py-3 px-4">
                                                    <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold border ${badge.cls}`}>
                                                        <BadgeIcon className="h-3 w-3" />
                                                        {badge.label}
                                                    </span>
                                                </td>
                                                <td className="py-3 px-4 text-slate-700 max-w-xs truncate" title={item.description}>
                                                    {item.description}
                                                </td>
                                                <td className="py-3 px-4 font-mono text-[11px] text-slate-500" dir="ltr">
                                                    {getSubjectShort(item.subject_type, item.subject_id)}
                                                </td>
                                                <td className="py-3 px-4 font-mono text-[11px] text-slate-600" dir="ltr">
                                                    {item.properties?.ip || '—'}
                                                </td>
                                                <td className="py-3 px-4 text-end">
                                                    <button
                                                        type="button"
                                                        onClick={() => setSelectedLog(item)}
                                                        className="p-1.5 rounded-lg border border-slate-200 text-slate-600 hover:text-[var(--tenant-primary)] hover:bg-slate-50 cursor-pointer"
                                                        title={t('logs.view_details')}
                                                    >
                                                        <Eye className="h-3.5 w-3.5" />
                                                    </button>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {meta.last_page > 1 && (
                        <div className="p-4 border-t border-slate-100">
                            <Pagination
                                currentPage={meta.current_page}
                                lastPage={meta.last_page}
                                onPageChange={(p) => setPage(p)}
                            />
                        </div>
                    )}
                </Card>
            ) : (
                <Card padding="none" className="overflow-hidden">
                    <div className="p-4 border-b border-slate-100 flex items-center justify-between bg-slate-50/60">
                        <div>
                            <h3 className="font-bold text-sm text-slate-900">{t('logs.blocked_title')}</h3>
                            <p className="text-xs text-slate-500 mt-0.5">{t('logs.blocked_sub')}</p>
                        </div>
                        <Button size="sm" icon={<Plus className="h-3.5 w-3.5" />} onClick={() => setIsBlockModalOpen(true)}>
                            {t('logs.block_ip_btn')}
                        </Button>
                    </div>

                    {blockedLoading ? (
                        <div className="py-16 flex justify-center">
                            <div className="animate-spin rounded-full h-7 w-7 border-b-2 border-[var(--tenant-primary)]" />
                        </div>
                    ) : blockedIps.length === 0 ? (
                        <div className="py-16 text-center text-xs text-slate-400">
                            <CheckCircle2 className="h-10 w-10 mx-auto mb-2 text-emerald-400 opacity-70" />
                            {t('logs.no_blocked_ips')}
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs text-start">
                                <thead className="bg-slate-50 text-slate-500 border-b border-slate-200/70">
                                    <tr>
                                        <th className="py-3 px-4 text-start font-bold">IP Address</th>
                                        <th className="py-3 px-4 text-start font-bold">{t('logs.col_reason')}</th>
                                        <th className="py-3 px-4 text-start font-bold">{t('logs.col_attempts')}</th>
                                        <th className="py-3 px-4 text-start font-bold">{t('logs.col_blocked_by')}</th>
                                        <th className="py-3 px-4 text-start font-bold">{t('logs.col_expires')}</th>
                                        <th className="py-3 px-4 text-end font-bold">{t('common.actions')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {blockedIps.map((ip) => (
                                        <tr key={ip.id} className="hover:bg-slate-50/70">
                                            <td className="py-3 px-4 font-mono font-bold text-rose-700" dir="ltr">{ip.ip_address}</td>
                                            <td className="py-3 px-4 text-slate-700">{ip.reason || '—'}</td>
                                            <td className="py-3 px-4 font-semibold">{ip.attempts_count}</td>
                                            <td className="py-3 px-4 text-slate-600">{ip.blocker?.name || t('logs.auto_system')}</td>
                                            <td className="py-3 px-4 text-slate-500">
                                                {ip.expires_at ? formatDate(ip.expires_at) : t('logs.permanent')}
                                            </td>
                                            <td className="py-3 px-4 text-end">
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    loading={unblockMutation.isPending}
                                                    onClick={() => handleUnblock(ip)}
                                                >
                                                    {t('logs.unblock_btn')}
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Card>
            )}

            {/* Log Details Modal */}
            <Modal
                isOpen={!!selectedLog}
                onClose={() => setSelectedLog(null)}
                size="lg"
                title={t('logs.details_modal_title')}
                icon={Eye}
                secondaryAction={{ label: t('common.close'), onClick: () => setSelectedLog(null) }}
            >
                {selectedLog && (
                    <div className="space-y-4 text-xs">
                        <div className="grid grid-cols-2 gap-3 bg-slate-50 p-3 rounded-xl border border-slate-200/70">
                            <div>
                                <span className="text-slate-400 block">{t('logs.col_time')}</span>
                                <span className="font-semibold text-slate-800">{formatDate(selectedLog.created_at)}</span>
                            </div>
                            <div>
                                <span className="text-slate-400 block">{t('logs.col_employee')}</span>
                                <span className="font-semibold text-slate-800">{selectedLog.causer?.name || t('logs.system_guest')}</span>
                            </div>
                            <div>
                                <span className="text-slate-400 block">IP</span>
                                <span className="font-mono text-slate-800" dir="ltr">{selectedLog.properties?.ip || '—'}</span>
                            </div>
                            <div>
                                <span className="text-slate-400 block">{t('logs.col_subject')}</span>
                                <span className="font-mono text-slate-800" dir="ltr">{getSubjectShort(selectedLog.subject_type, selectedLog.subject_id)}</span>
                            </div>
                        </div>

                        {selectedLog.properties?.user_agent && (
                            <div className="bg-slate-50 p-3 rounded-xl border border-slate-200/70">
                                <span className="text-slate-400 block mb-1">User Agent</span>
                                <p className="font-mono text-[11px] text-slate-600 break-all" dir="ltr">{selectedLog.properties.user_agent}</p>
                            </div>
                        )}

                        {selectedLog.properties && Object.keys(selectedLog.properties).length > 0 && (
                            <div>
                                <span className="font-bold text-slate-700 block mb-1.5">{t('logs.properties_json')}</span>
                                <pre className="bg-slate-900 text-emerald-300 p-3 rounded-xl text-[11px] font-mono overflow-x-auto max-h-64" dir="ltr">
                                    {JSON.stringify(selectedLog.properties, null, 2)}
                                </pre>
                            </div>
                        )}
                    </div>
                )}
            </Modal>

            {/* Block IP Modal */}
            <Modal
                isOpen={isBlockModalOpen}
                onClose={() => setIsBlockModalOpen(false)}
                size="md"
                title={t('logs.block_ip_btn')}
                icon={Ban}
                iconVariant="danger"
                primaryAction={{
                    label: t('logs.block_ip_btn'),
                    onClick: () => blockMutation.mutate(),
                    loading: blockMutation.isPending,
                    disabled: !blockIpValue.trim(),
                }}
                secondaryAction={{ label: t('common.cancel'), onClick: () => setIsBlockModalOpen(false) }}
            >
                <div className="space-y-4">
                    <div>
                        <label className="block text-xs font-bold text-slate-700 mb-1">IP Address *</label>
                        <input
                            type="text"
                            dir="ltr"
                            value={blockIpValue}
                            onChange={(e) => setBlockIpValue(e.target.value)}
                            placeholder="192.168.1.50"
                            className="w-full px-3 py-2 text-xs rounded-xl border border-slate-200 font-mono"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-bold text-slate-700 mb-1">{t('logs.col_reason')}</label>
                        <input
                            type="text"
                            value={blockReason}
                            onChange={(e) => setBlockReason(e.target.value)}
                            placeholder={t('logs.block_reason_ph')}
                            className="w-full px-3 py-2 text-xs rounded-xl border border-slate-200"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-bold text-slate-700 mb-1">{t('logs.duration_label')}</label>
                        <select
                            value={blockDuration}
                            onChange={(e) => setBlockDuration(e.target.value)}
                            className="w-full px-3 py-2 text-xs rounded-xl border border-slate-200 bg-white"
                        >
                            <option value="60">{t('logs.duration_1h')}</option>
                            <option value="1440">{t('logs.duration_24h')}</option>
                            <option value="10080">{t('logs.duration_7d')}</option>
                            <option value="permanent">{t('logs.permanent')}</option>
                        </select>
                    </div>
                </div>
            </Modal>
        </div>
    );
};
