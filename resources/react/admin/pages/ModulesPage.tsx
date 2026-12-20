import React, { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import {
    Activity,
    AlertTriangle,
    Blocks,
    Cookie,
    Check,
    CheckCircle2,
    Crown,
    Download,
    Lock,
    Power,
    RefreshCw,
    Search,
    Settings,
    Sparkles,
    MessageCircle,
    ShieldCheck,
    Store,
    Trash2,
} from 'lucide-react';
import { apiClient } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { Card } from '../components/ui/Card';
import { Button } from '../components/ui/Button';

interface ModuleDescriptor {
    key: string;
    name: string;
    description?: string;
    version?: string;
    enabled: boolean;
    admin?: {
        path?: string;
        label?: string;
    };
    permissions?: string[];
    /** module.json "edition": "enterprise" */
    requires_enterprise?: boolean;
    /** false: enterprise module on a standard install (cannot be enabled) */
    available?: boolean;
    /** "marketplace": downloaded from the base project (can be updated / removed here) */
    distribution?: 'marketplace' | 'bundled';
}

/**
 * Odoo-inspired visual cover + app icon tile tailored to each module.
 */
const ModuleArtwork: React.FC<{ moduleKey: string; enabled: boolean }> = ({ moduleKey, enabled }) => {
    if (moduleKey === 'whatsapp') {
        return (
            <div className="relative h-28 w-full overflow-hidden bg-gradient-to-br from-emerald-500 via-teal-600 to-emerald-800 p-4 flex items-center justify-between">
                {/* Decorative SVG background waves & chat bubbles */}
                <svg
                    className="absolute inset-0 h-full w-full opacity-15 pointer-events-none"
                    viewBox="0 0 320 120"
                    fill="none"
                    aria-hidden="true"
                >
                    <circle cx="270" cy="24" r="52" stroke="white" strokeWidth="1.5" strokeDasharray="4 4" />
                    <circle cx="270" cy="24" r="30" stroke="white" strokeWidth="1.5" />
                    <path
                        d="M0 95C60 70 120 115 190 85C240 65 280 80 320 60V120H0V95Z"
                        fill="white"
                    />
                </svg>

                {/* Odoo-style App Icon Tile */}
                <div className="relative z-10 flex items-center gap-3">
                    <div className="h-14 w-14 rounded-2xl bg-white/95 shadow-lg shadow-emerald-950/20 flex items-center justify-center border border-white/60">
                        <svg className="h-8 w-8 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
                            <path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z" />
                            <path d="M9.5 9.5c.3 1.8 2.2 3.7 4 4l1.2-.8c.3-.2.7-.1.9.2l.8 1.2c.2.3.1.7-.2.9-.8.5-1.9.6-3 .2-2.4-.9-4.5-3-5.4-5.4-.4-1.1-.3-2.2.2-3 .2-.3.6-.4.9-.2l1.2.8c.3.2.4.6.2.9l-.8 1.2z" fill="currentColor" stroke="none" />
                        </svg>
                    </div>
                </div>

                {/* Floating decorative mini cards */}
                <div className="relative z-10 hidden sm:flex flex-col items-end gap-1.5 opacity-90">
                    <div className="px-2.5 py-1 rounded-lg bg-white/15 backdrop-blur-xs border border-white/20 text-[10px] font-semibold text-white flex items-center gap-1.5">
                        <MessageCircle className="h-3 w-3" />
                        <span>Cloud API</span>
                    </div>
                    <span className={`h-2 w-2 rounded-full ${enabled ? 'bg-lime-300 animate-pulse' : 'bg-white/40'}`} />
                </div>
            </div>
        );
    }

    if (moduleKey === 'ai-assistant') {
        return (
            <div className="relative h-28 w-full overflow-hidden bg-gradient-to-br from-indigo-600 via-violet-600 to-purple-800 p-4 flex items-center justify-between">
                {/* Decorative SVG neural grid */}
                <svg
                    className="absolute inset-0 h-full w-full opacity-20 pointer-events-none"
                    viewBox="0 0 320 120"
                    fill="none"
                    aria-hidden="true"
                >
                    <circle cx="255" cy="35" r="44" stroke="white" strokeWidth="1.2" strokeDasharray="3 3" />
                    <circle cx="290" cy="85" r="26" stroke="white" strokeWidth="1.2" />
                    <path d="M180 20 L255 35 L290 85 L210 95 Z" stroke="white" strokeWidth="1" />
                    <circle cx="180" cy="20" r="3" fill="white" />
                    <circle cx="255" cy="35" r="4" fill="white" />
                    <circle cx="290" cy="85" r="3" fill="white" />
                    <circle cx="210" cy="95" r="3" fill="white" />
                </svg>

                {/* Odoo-style App Icon Tile (Google Gemini Logo) */}
                <div className="relative z-10 flex items-center gap-3">
                    <div className="h-14 w-14 rounded-2xl bg-white shadow-lg shadow-indigo-950/30 flex items-center justify-center border border-white/70">
                        <svg className="h-9 w-9" viewBox="0 0 28 28" fill="none" aria-label="Gemini">
                            <defs>
                                <linearGradient id="geminiGrad" x1="2" y1="2" x2="26" y2="26" gradientUnits="userSpaceOnUse">
                                    <stop offset="0%" stopColor="#1C7DFF" />
                                    <stop offset="45%" stopColor="#6366F1" />
                                    <stop offset="80%" stopColor="#A855F7" />
                                    <stop offset="100%" stopColor="#EC4899" />
                                </linearGradient>
                            </defs>
                            <path
                                d="M14 2C14.35 8.65 19.35 13.65 26 14C19.35 14.35 14.35 19.35 14 26C13.65 19.35 8.65 14.35 2 14C8.65 13.65 13.65 8.65 14 2Z"
                                fill="url(#geminiGrad)"
                            />
                        </svg>
                    </div>
                </div>

                <div className="relative z-10 hidden sm:flex flex-col items-end gap-1.5 opacity-90">
                    <div className="px-2.5 py-1 rounded-lg bg-white/15 backdrop-blur-xs border border-white/20 text-[10px] font-semibold text-white flex items-center gap-1.5">
                        <Sparkles className="h-3 w-3" />
                        <span>Gemini AI</span>
                    </div>
                    <span className={`h-2 w-2 rounded-full ${enabled ? 'bg-cyan-300 animate-pulse' : 'bg-white/40'}`} />
                </div>
            </div>
        );
    }

    if (moduleKey === 'visitor-tracking') {
        return (
            <div className="relative h-28 w-full overflow-hidden bg-gradient-to-br from-sky-500 via-blue-600 to-indigo-800 p-4 flex items-center justify-between">
                {/* Decorative SVG: visitor path across pages + traffic sparkline */}
                <svg className="absolute inset-0 h-full w-full opacity-25 pointer-events-none" viewBox="0 0 320 120" fill="none" aria-hidden="true">
                    <path d="M150 92 C185 92 180 40 215 40 S250 78 280 62 S305 24 320 28" stroke="white" strokeWidth="1.6" strokeDasharray="5 4" />
                    <circle cx="150" cy="92" r="4" fill="white" />
                    <circle cx="215" cy="40" r="4" fill="white" />
                    <circle cx="280" cy="62" r="4" fill="white" />
                    <path d="M0 120 L0 100 L40 96 L70 104 L105 88 L140 98 L175 80 L210 90 L250 70 L290 78 L320 60 L320 120 Z" fill="white" fillOpacity="0.35" />
                    <circle cx="300" cy="100" r="34" stroke="white" strokeWidth="1.2" strokeDasharray="2 4" />
                </svg>

                <div className="relative z-10 flex items-center gap-3">
                    <div className="h-14 w-14 rounded-2xl bg-white shadow-lg shadow-blue-950/30 flex items-center justify-center border border-white/70">
                        {/* Cookie with a location pin: consent + visitor journey */}
                        <svg className="h-9 w-9" viewBox="0 0 32 32" fill="none" aria-hidden="true">
                            <defs>
                                <linearGradient id="vtCookie" x1="4" y1="4" x2="28" y2="28" gradientUnits="userSpaceOnUse">
                                    <stop offset="0%" stopColor="#F59E0B" />
                                    <stop offset="100%" stopColor="#D97706" />
                                </linearGradient>
                                <linearGradient id="vtPin" x1="18" y1="14" x2="30" y2="30" gradientUnits="userSpaceOnUse">
                                    <stop offset="0%" stopColor="#0EA5E9" />
                                    <stop offset="100%" stopColor="#4338CA" />
                                </linearGradient>
                            </defs>
                            <path d="M15 3.2a6 6 0 0 0 6.4 6.4 5 5 0 0 0 5.4 5.4A12.2 12.2 0 1 1 15 3.2Z" fill="url(#vtCookie)" />
                            <circle cx="9.5" cy="12" r="1.7" fill="#78350F" />
                            <circle cx="14" cy="18.5" r="1.5" fill="#78350F" />
                            <circle cx="8.5" cy="20" r="1.2" fill="#78350F" />
                            <circle cx="15.5" cy="11" r="1" fill="#78350F" />
                            <path d="M24 31s5.5-5.2 5.5-9.3a5.5 5.5 0 0 0-11 0C18.5 25.8 24 31 24 31Z" fill="url(#vtPin)" stroke="white" strokeWidth="1.4" />
                            <circle cx="24" cy="21.6" r="1.9" fill="white" />
                        </svg>
                    </div>
                </div>

                <div className="relative z-10 hidden sm:flex flex-col items-end gap-1 self-end opacity-90">
                    <div className="px-2.5 py-1 rounded-lg bg-white/15 backdrop-blur-xs border border-white/20 text-[10px] font-semibold text-white flex items-center gap-1.5">
                        <Cookie className="h-3 w-3" />
                        <span>Consent Mode v2</span>
                    </div>
                    <div className="px-2.5 py-1 rounded-lg bg-white/15 backdrop-blur-xs border border-white/20 text-[10px] font-semibold text-white flex items-center gap-1.5">
                        <Activity className="h-3 w-3" />
                        <span>Live journeys</span>
                    </div>
                    <span className={`h-2 w-2 rounded-full ${enabled ? 'bg-sky-200 animate-pulse' : 'bg-white/40'}`} />
                </div>
            </div>
        );
    }

    if (moduleKey === 'mobile-app') {
        return (
            <div className="relative h-28 w-full overflow-hidden bg-gradient-to-br from-zinc-950 via-slate-900 to-indigo-950 p-4 flex items-center justify-between">
                {/* Decorative SVG: blue glow + phone outline + sparkles */}
                <svg className="absolute inset-0 h-full w-full pointer-events-none" viewBox="0 0 320 120" fill="none" aria-hidden="true">
                    <circle cx="40" cy="60" r="60" fill="#3B82F6" fillOpacity="0.22" />
                    <circle cx="300" cy="10" r="50" fill="#8B5CF6" fillOpacity="0.18" />
                    <path d="M110 22 l1.6 3.8 3.8 1.6 -3.8 1.6 -1.6 3.8 -1.6 -3.8 -3.8 -1.6 3.8 -1.6z" fill="#FDE68A" fillOpacity="0.7" />
                </svg>

                {/* App Store style icon + Enterprise */}
                <div className="relative z-10 flex items-center gap-3">
                    <div className="h-14 w-14 rounded-[1.1rem] bg-gradient-to-b from-sky-400 to-blue-600 shadow-lg shadow-blue-950/50 ring-1 ring-white/30 flex items-center justify-center">
                        <svg className="h-9 w-9" viewBox="0 0 32 32" fill="none" aria-hidden="true">
                            <g stroke="white" strokeWidth="2.8" strokeLinecap="round">
                                <path d="M19 7.5 10.4 23" />
                                <path d="M13 7.5 21.6 23" />
                                <path d="M8 18.6h16" />
                            </g>
                        </svg>
                    </div>
                </div>

                {/* Store badges (Enterprise is already shown under the title) */}
                <div className="relative z-10 hidden sm:flex items-center gap-1.5 self-end" dir="ltr">
                    <div className="flex items-center gap-1.5 rounded-lg bg-black px-2.5 py-1 ring-1 ring-white/35 shadow-md">
                        <svg className="h-4 w-4" viewBox="0 0 24 24" fill="white" aria-hidden="true">
                            <path d="M16.37 12.7c-.03-2.65 2.17-3.93 2.27-3.99-1.24-1.81-3.16-2.06-3.84-2.09-1.63-.17-3.19.96-4.02.96-.83 0-2.11-.94-3.47-.91-1.78.03-3.43 1.04-4.35 2.63-1.86 3.22-.48 7.98 1.33 10.6.89 1.28 1.94 2.71 3.32 2.66 1.33-.05 1.84-.86 3.45-.86 1.61 0 2.06.86 3.47.83 1.43-.02 2.34-1.3 3.22-2.58 1.02-1.48 1.43-2.92 1.46-2.99-.03-.01-2.8-1.08-2.84-4.26ZM13.74 4.92c.73-.89 1.23-2.12 1.09-3.35-1.06.04-2.33.7-3.09 1.59-.68.78-1.27 2.04-1.11 3.24 1.18.09 2.38-.6 3.11-1.48Z" />
                        </svg>
                        <span className="flex flex-col leading-none text-white">
                            <span className="text-[7px] opacity-80">Download on the</span>
                            <span className="text-[11px] font-semibold tracking-tight">App Store</span>
                        </span>
                    </div>
                    <div className="flex items-center gap-1.5 rounded-lg bg-black px-2.5 py-1 ring-1 ring-white/35 shadow-md">
                        <svg className="h-4 w-4" viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M4 2.6 14 12 4 21.4c-.4-.3-.7-.8-.7-1.4V4c0-.6.3-1.1.7-1.4Z" fill="#00A0FF" />
                            <path d="M4 2.6c.5-.4 1.2-.4 1.8 0l11.5 6.6L14 12 4 2.6Z" fill="#00D46A" />
                            <path d="M4 21.4 14 12l3.3 2.8-11.5 6.6c-.6.4-1.3.4-1.8 0Z" fill="#FF3A44" />
                            <path d="M17.3 9.2 20.6 11c.8.5.8 1.6 0 2l-3.3 1.8L14 12l3.3-2.8Z" fill="#FFC400" />
                        </svg>
                        <span className="flex flex-col leading-none text-white">
                            <span className="text-[7px] opacity-80 uppercase">Get it on</span>
                            <span className="text-[11px] font-semibold tracking-tight">Google Play</span>
                        </span>
                    </div>
                </div>
            </div>
        );
    }

    return (
        <div className="relative h-28 w-full overflow-hidden bg-gradient-to-br from-slate-700 via-slate-800 to-slate-900 p-4 flex items-center justify-between">
            <svg
                className="absolute inset-0 h-full w-full opacity-10 pointer-events-none"
                viewBox="0 0 320 120"
                fill="none"
                aria-hidden="true"
            >
                <rect x="210" y="-10" width="90" height="90" rx="20" stroke="white" strokeWidth="2" />
                <rect x="245" y="40" width="70" height="70" rx="16" stroke="white" strokeWidth="1.5" />
            </svg>
            <div className="relative z-10 h-14 w-14 rounded-2xl bg-white/95 shadow-lg flex items-center justify-center border border-white/60">
                <Blocks className="h-7 w-7 text-slate-700" />
            </div>
        </div>
    );
};

export const ModulesPage: React.FC = () => {
    const { t } = useTranslation('admin');
    const { hasRole } = useAuth();
    const isAdmin = hasRole('admin');
    const queryClient = useQueryClient();

    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState<'all' | 'enabled' | 'disabled'>('all');
    const [pendingKey, setPendingKey] = useState<string | null>(null);

    const { data: modulesData, isLoading } = useQuery<ModuleDescriptor[]>({
        queryKey: ['admin', 'modules'],
        queryFn: async () => {
            const res = await apiClient.get('/modules');
            return res.data?.data || [];
        },
    });

    const enableMutation = useMutation({
        mutationFn: (key: string) => {
            setPendingKey(key);
            return apiClient.post(`/modules/${key}/enable`);
        },
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['admin', 'modules'] }),
        onSettled: () => setPendingKey(null),
    });

    const disableMutation = useMutation({
        mutationFn: (key: string) => {
            setPendingKey(key);
            return apiClient.post(`/modules/${key}/disable`);
        },
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['admin', 'modules'] }),
        onSettled: () => setPendingKey(null),
    });

    // Marketplace: modules the base project offers for download (admins only).
    const { data: store } = useQuery<MarketplacePayload>({
        queryKey: ['admin', 'modules', 'marketplace'],
        queryFn: async () => (await apiClient.get('/modules/marketplace')).data.data,
        enabled: isAdmin,
        staleTime: 5 * 60 * 1000,
    });

    const [storeError, setStoreError] = useState<string | null>(null);

    const downloadMutation = useMutation({
        mutationFn: (key: string) => {
            setPendingKey(key);
            setStoreError(null);
            return apiClient.post(`/modules/${key}/download`);
        },
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['admin', 'modules'] }),
        onError: (error: unknown) => setStoreError(errorMessage(error) ?? t('modules.store.install_failed')),
        onSettled: () => setPendingKey(null),
    });

    const removeMutation = useMutation({
        mutationFn: (key: string) => {
            setPendingKey(key);
            setStoreError(null);
            return apiClient.delete(`/modules/${key}`);
        },
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['admin', 'modules'] }),
        onError: (error: unknown) => setStoreError(errorMessage(error) ?? t('modules.store.remove_failed')),
        onSettled: () => setPendingKey(null),
    });

    const storeModules = store?.modules ?? [];
    const storeByKey = useMemo(() => new Map(storeModules.map((m) => [m.key, m])), [storeModules]);
    const notInstalled = storeModules.filter((m) => !m.installed);

    const modules = modulesData || [];

    const filteredModules = useMemo(() => {
        const q = search.trim().toLowerCase();
        return modules.filter((m) => {
            if (statusFilter === 'enabled' && !m.enabled) return false;
            if (statusFilter === 'disabled' && m.enabled) return false;
            if (!q) return true;
            const localName = String(t(`modules.items.${m.key}.name`, { defaultValue: m.name })).toLowerCase();
            const localDesc = String(t(`modules.items.${m.key}.desc`, { defaultValue: m.description || '' })).toLowerCase();
            return (
                m.key.toLowerCase().includes(q) ||
                m.name.toLowerCase().includes(q) ||
                localName.includes(q) ||
                localDesc.includes(q)
            );
        });
    }, [modules, search, statusFilter, t]);

    const getSettingsPath = (m: ModuleDescriptor): string => {
        if (m.key === 'whatsapp') return '/admin/settings?tab=module:whatsapp';
        if (m.admin?.path) return m.admin.path;
        return `/admin/settings?tab=module:${m.key}`;
    };

    return (
        <div className="space-y-6">
            {/* Header & Odoo Apps Search/Filter Bar */}
            <div className="bg-white rounded-2xl border border-slate-200/80 p-5 shadow-xs flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                <div className="flex items-center gap-3">
                    <div className="h-11 w-11 rounded-2xl bg-[var(--tenant-primary,#1877F2)]/10 text-[var(--tenant-primary,#1877F2)] flex items-center justify-center shrink-0">
                        <Blocks className="h-5 w-5" />
                    </div>
                    <div>
                        <h1 className="text-lg font-bold text-slate-900">{t('modules.title')}</h1>
                        <p className="text-xs text-slate-500 mt-0.5">{t('modules.subtitle')}</p>
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2.5">
                    {/* Search */}
                    <div className="relative">
                        <Search className="absolute start-3 top-2.5 h-3.5 w-3.5 text-slate-400" />
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={t('modules.search_ph')}
                            className="ps-8 pe-3 py-1.5 text-xs rounded-xl border border-slate-200 bg-slate-50 focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-[var(--tenant-primary)]/20 focus:border-[var(--tenant-primary)] w-48 sm:w-56"
                        />
                    </div>

                    {/* Filter Pills */}
                    <div className="inline-flex rounded-xl bg-slate-100 p-1 text-xs font-semibold">
                        {(['all', 'enabled', 'disabled'] as const).map((filterKey) => (
                            <button
                                key={filterKey}
                                type="button"
                                onClick={() => setStatusFilter(filterKey)}
                                className={`px-3 py-1 rounded-lg transition-all cursor-pointer ${
                                    statusFilter === filterKey
                                        ? 'bg-white text-slate-900 shadow-2xs'
                                        : 'text-slate-500 hover:text-slate-800'
                                }`}
                            >
                                {t(`modules.filter_${filterKey}`)}
                            </button>
                        ))}
                    </div>
                </div>
            </div>

            {/* Apps Grid */}
            {isLoading ? (
                <div className="flex justify-center py-20 bg-white rounded-2xl border border-slate-100">
                    <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-[var(--tenant-primary)]"></div>
                </div>
            ) : filteredModules.length === 0 ? (
                <Card>
                    <div className="text-center py-12 text-slate-400 text-xs">
                        <Blocks className="h-10 w-10 mx-auto mb-2 opacity-40" />
                        {t('modules.empty')}
                    </div>
                </Card>
            ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
                    {filteredModules.map((m) => {
                        const displayName = String(t(`modules.items.${m.key}.name`, { defaultValue: m.name }));
                        const displayDesc = String(t(`modules.items.${m.key}.desc`, { defaultValue: m.description || '' }));
                        const isBusy = pendingKey === m.key && (enableMutation.isPending || disableMutation.isPending || removeMutation.isPending);
                        const storeEntry = storeByKey.get(m.key);
                        const isUpdating = pendingKey === m.key && downloadMutation.isPending;

                        return (
                            <div
                                key={m.key}
                                className="group bg-white rounded-2xl border border-slate-200/80 shadow-xs hover:shadow-md hover:border-slate-300 transition-all overflow-hidden flex flex-col justify-between"
                            >
                                <div>
                                    {/* Top Visual Cover */}
                                    <div className="relative">
                                        <ModuleArtwork moduleKey={m.key} enabled={m.enabled} />

                                        {/* Status Pill Overlay */}
                                        <div className="absolute top-3 end-3 flex items-center gap-1.5">
                                            <span
                                                className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold backdrop-blur-md shadow-xs ${
                                                    m.enabled
                                                        ? 'bg-emerald-500/90 text-white'
                                                        : 'bg-slate-900/70 text-slate-200'
                                                }`}
                                            >
                                                {m.enabled && <CheckCircle2 className="h-3 w-3" />}
                                                <span>{m.enabled ? t('modules.installed') : t('common.disabled')}</span>
                                            </span>
                                        </div>
                                    </div>

                                    {/* App Body */}
                                    <div className="p-5 space-y-2.5">
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <h3 className="font-bold text-base text-slate-900 leading-tight">{displayName}</h3>
                                                <div className="flex items-center gap-2 mt-1">
                                                    <span className="text-[11px] font-mono text-slate-400 bg-slate-100 px-1.5 py-0.5 rounded">
                                                        {m.key}
                                                    </span>
                                                    {m.version && (
                                                        <span className="text-[11px] font-mono text-slate-400">
                                                            v{m.version}
                                                        </span>
                                                    )}
                                                    {m.requires_enterprise && (
                                                        <span className="inline-flex items-center gap-1 rounded-full bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-700">
                                                            <Crown className="h-3 w-3" /> Enterprise
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                        </div>

                                        {displayDesc && (
                                            <p className="text-xs text-slate-600 leading-relaxed line-clamp-2 min-h-[2.5rem]">
                                                {displayDesc}
                                            </p>
                                        )}

                                        <div className="pt-1 flex items-center gap-1.5 text-[11px] text-slate-400">
                                            <ShieldCheck className="h-3.5 w-3.5 text-slate-400" />
                                            <span>{t('modules.permissions_count', { count: m.permissions?.length || 0 })}</span>
                                        </div>
                                    </div>
                                </div>

                                {/* Odoo-Style Action Footer */}
                                <div className="px-5 py-3.5 bg-slate-50/80 border-t border-slate-100 flex items-center justify-between gap-2">
                                    {m.enabled ? (
                                        <Link
                                            to={getSettingsPath(m)}
                                            className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-[var(--tenant-primary,#1877F2)] hover:opacity-90 text-white text-xs font-bold transition-all shadow-2xs"
                                        >
                                            <Settings className="h-3.5 w-3.5" />
                                            <span>{t('modules.settings_btn')}</span>
                                        </Link>
                                    ) : (
                                        <span className="text-[11px] text-slate-400 font-medium">
                                            {t('modules.enable_to_configure')}
                                        </span>
                                    )}

                                    {isAdmin && storeEntry?.update_available && (
                                        <Button variant="outline" size="sm" loading={isUpdating} onClick={() => downloadMutation.mutate(m.key)}
                                            className="!text-sky-700 !border-sky-200 hover:!bg-sky-50">
                                            <RefreshCw className="h-3.5 w-3.5 me-1" /> {t('modules.store.update_to', { version: storeEntry.version })}
                                        </Button>
                                    )}

                                    {isAdmin && !m.enabled && m.distribution === 'marketplace' && (
                                        <button type="button" title={t('modules.store.remove_hint')} aria-label={t('modules.store.remove')}
                                            disabled={isBusy}
                                            onClick={() => window.confirm(t('modules.store.remove_confirm')) && removeMutation.mutate(m.key)}
                                            className="ms-auto p-2 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 disabled:opacity-50 cursor-pointer">
                                            <Trash2 className="h-3.5 w-3.5" />
                                        </button>
                                    )}

                                    {isAdmin && (
                                        m.enabled ? (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                loading={isBusy}
                                                onClick={() => disableMutation.mutate(m.key)}
                                                className="!text-rose-600 !border-rose-200 hover:!bg-rose-50"
                                            >
                                                <Power className="h-3.5 w-3.5 me-1" /> {t('modules.disable')}
                                            </Button>
                                        ) : m.available === false ? (
                                            <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-violet-700" title={t('modules.enterprise_only_hint')}>
                                                <Crown className="h-3.5 w-3.5" /> {t('modules.enterprise_only')}
                                            </span>
                                        ) : (
                                            <Button
                                                variant="primary"
                                                size="sm"
                                                loading={isBusy}
                                                onClick={() => enableMutation.mutate(m.key)}
                                            >
                                                <Check className="h-3.5 w-3.5 me-1" /> {t('modules.enable')}
                                            </Button>
                                        )
                                    )}
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {/* Module store (downloaded from the base project) */}
            {isAdmin && store && (store.error || storeError) && (
                <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-xs text-amber-800 flex items-center gap-2">
                    <AlertTriangle className="h-4 w-4 shrink-0" />
                    <span>{storeError ?? store.error}</span>
                </div>
            )}

            {isAdmin && store && !store.configured && !store.serving && (
                <div className="rounded-2xl border border-dashed border-slate-300 bg-white px-5 py-4 flex items-start gap-3">
                    <span className="h-9 w-9 rounded-xl bg-slate-100 text-slate-500 flex items-center justify-center shrink-0"><Store className="h-4.5 w-4.5" /></span>
                    <div className="text-xs text-slate-600 space-y-1">
                        <p className="font-bold text-slate-800">{t('modules.store.connect_title')}</p>
                        <p>{t('modules.store.connect_desc')}</p>
                        <code className="block font-mono text-[11px] text-slate-500" dir="ltr">SITEKIT_MARKETPLACE_URL=… · SITEKIT_LICENSE_KEY=…</code>
                    </div>
                </div>
            )}

            {isAdmin && notInstalled.length > 0 && (
                <section className="space-y-3">
                    <div className="flex items-center gap-2">
                        <Store className="h-4.5 w-4.5 text-[var(--tenant-primary)]" />
                        <h2 className="text-sm font-bold text-slate-900">{t('modules.store.title')}</h2>
                        <span className="text-[11px] text-slate-500">{t('modules.store.subtitle')}</span>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
                        {notInstalled.map((m) => {
                            const displayName = String(t(`modules.items.${m.key}.name`, { defaultValue: m.name }));
                            const displayDesc = String(t(`modules.items.${m.key}.desc`, { defaultValue: m.description || '' }));
                            const installing = pendingKey === m.key && downloadMutation.isPending;

                            return (
                                <div key={m.key} className="bg-white rounded-2xl border border-slate-200/80 shadow-xs hover:shadow-md transition-all overflow-hidden flex flex-col justify-between">
                                    <div>
                                        <div className="relative">
                                            <ModuleArtwork moduleKey={m.key} enabled={false} />
                                            <div className="absolute top-3 end-3">
                                                <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-bold bg-white/90 text-slate-700 shadow-xs">
                                                    <Download className="h-3 w-3" /> {t('modules.store.not_installed')}
                                                </span>
                                            </div>
                                        </div>
                                        <div className="p-5 space-y-2.5">
                                            <h3 className="font-bold text-base text-slate-900 leading-tight">{displayName}</h3>
                                            <div className="flex items-center gap-2">
                                                <span className="text-[11px] font-mono text-slate-400 bg-slate-100 px-1.5 py-0.5 rounded">{m.key}</span>
                                                <span className="text-[11px] font-mono text-slate-400">v{m.version}</span>
                                                {m.size ? <span className="text-[11px] text-slate-400">{formatSize(m.size)}</span> : null}
                                                {m.requires_enterprise && (
                                                    <span className="inline-flex items-center gap-1 rounded-full bg-violet-100 px-2 py-0.5 text-[10px] font-bold text-violet-700">
                                                        <Crown className="h-3 w-3" /> Enterprise
                                                    </span>
                                                )}
                                            </div>
                                            {displayDesc && <p className="text-xs text-slate-600 leading-relaxed line-clamp-2 min-h-[2.5rem]">{displayDesc}</p>}
                                        </div>
                                    </div>
                                    <div className="px-5 py-3.5 bg-slate-50/80 border-t border-slate-100 flex items-center justify-between gap-2">
                                        <span className="text-[11px] text-slate-400">{t('modules.store.from_base')}</span>
                                        {!m.entitled ? (
                                            <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-slate-500" title={t('modules.store.not_in_license_hint')}>
                                                <Lock className="h-3.5 w-3.5" /> {t('modules.store.not_in_license')}
                                            </span>
                                        ) : !m.available ? (
                                            <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-violet-700" title={t('modules.enterprise_only_hint')}>
                                                <Crown className="h-3.5 w-3.5" /> {t('modules.enterprise_only')}
                                            </span>
                                        ) : (
                                            <Button variant="primary" size="sm" loading={installing} disabled={downloadMutation.isPending} onClick={() => downloadMutation.mutate(m.key)}>
                                                <Download className="h-3.5 w-3.5 me-1" /> {installing ? t('modules.store.installing') : t('modules.store.install')}
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </section>
            )}
        </div>
    );
};

interface MarketplaceModule {
    key: string;
    name: string;
    description?: string | null;
    version: string;
    size?: number;
    entitled: boolean;
    requires_enterprise: boolean;
    available: boolean;
    installed: boolean;
    installed_version: string | null;
    update_available: boolean;
}

interface MarketplacePayload {
    configured: boolean;
    serving: boolean;
    error: string | null;
    modules: MarketplaceModule[];
}

const formatSize = (bytes: number): string => (bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);

const errorMessage = (error: unknown): string | null => {
    const message = (error as { response?: { data?: { message?: unknown } } })?.response?.data?.message;
    return typeof message === 'string' && message !== '' ? message : null;
};
