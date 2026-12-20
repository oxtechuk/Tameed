import React, { useEffect, useMemo, useState } from 'react';
import { useLocation, useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { BarChart3, RefreshCw } from 'lucide-react';
import { useSalemConfig } from './SalemChat';
import { SalemSidePanel } from './SalemSidePanel';

/** The premium "سالم" mark: a faceted gem with a sparkle, drawn in currentColor-free gradients. */
export const SalemMark: React.FC<{ className?: string }> = ({ className = 'h-5 w-5' }) => (
    <svg viewBox="0 0 24 24" className={className} aria-hidden="true">
        <defs>
            <linearGradient id="salem-gem" x1="3" y1="3" x2="21" y2="21" gradientUnits="userSpaceOnUse">
                <stop offset="0" stopColor="#FDE68A" />
                <stop offset="0.5" stopColor="#FFFFFF" />
                <stop offset="1" stopColor="#FBCFE8" />
            </linearGradient>
        </defs>
        <path d="M12 2.5c.5 3.9 2.6 6 6.5 6.5-3.9.5-6 2.6-6.5 6.5-.5-3.9-2.6-6-6.5-6.5 3.9-.5 6-2.6 6.5-6.5Z" fill="url(#salem-gem)" />
        <path d="M18.5 14.5c.25 1.9 1.1 2.75 3 3-1.9.25-2.75 1.1-3 3-.25-1.9-1.1-2.75-3-3 1.9-.25 2.75-1.1 3-3Z" fill="#FDE68A" opacity="0.95" />
        <circle cx="5" cy="18.5" r="1.3" fill="#FFFFFF" opacity="0.8" />
    </svg>
);

/**
 * Header button that opens سالم in a small floating window from any admin page.
 * On a report page (/admin/reports/{section}) it summarizes the report on screen, with the same period and filters.
 */
export const SalemLauncher: React.FC = () => {
    const { t, i18n } = useTranslation('admin');
    const location = useLocation();
    const [searchParams] = useSearchParams();
    const { data: config } = useSalemConfig();
    const [open, setOpen] = useState(false);
    const [request, setRequest] = useState<{ id: number; text: string } | null>(null);

    const reportMatch = location.pathname.match(/^\/admin\/reports(?:\/([\w-]+))?\/?$/);
    const report = useMemo(() => {
        if (!reportMatch) {
            return null;
        }
        const key = reportMatch[1] ?? 'overview';
        const label = String(t(`reports.sections.${key}`, { defaultValue: key }));
        const from = searchParams.get('from');
        const to = searchParams.get('to');
        const filters = [
            searchParams.get('all') === '1'
                ? t('salem_launcher.all_time')
                : from && to ? t('salem_launcher.range', { from, to }) : '',
            searchParams.get('employee_id') ? `employee_id=${searchParams.get('employee_id')}` : '',
            searchParams.get('brand_id') ? `brand_id=${searchParams.get('brand_id')}` : '',
        ].filter(Boolean).join('، ');

        return { key, label, prompt: t('salem_launcher.report_prompt', { section: label, key, filters: filters ? ` (${filters})` : '' }) };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [reportMatch?.[0], reportMatch?.[1], searchParams, i18n.language]);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    if (!config?.available) {
        return null;
    }

    const name = i18n.language === 'en' ? 'Salem' : config.name;
    const summarize = () => report && config.ready && setRequest({ id: Date.now(), text: report.prompt });

    const toggle = () => {
        if (open) {
            setOpen(false);
            return;
        }
        setOpen(true);
        // A fresh window starts clean outside report pages (no stale summary request from an earlier page).
        setRequest(report && config.ready ? { id: Date.now(), text: report.prompt } : null);
    };

    return (
        <>
            <button
                type="button"
                onClick={toggle}
                title={report ? t('salem_launcher.summarize_title', { name }) : t('salem_launcher.ask', { name })}
                className={`group relative inline-flex items-center gap-2 overflow-hidden rounded-full border py-1 ps-1 pe-3.5 text-xs font-semibold transition cursor-pointer ${
                    open
                        ? 'border-[var(--tenant-primary)] bg-[var(--tenant-primary)]/10 text-[var(--tenant-primary)]'
                        : 'border-[var(--border-default)] bg-[var(--surface-primary)] text-[var(--text-primary)] hover:border-[var(--tenant-primary)]/40 hover:bg-[var(--tenant-primary)]/5'
                }`}
            >
                <span className="pointer-events-none absolute inset-y-0 -start-10 w-8 -skew-x-12 bg-white/50 blur-sm transition-all duration-700 group-hover:start-[110%]" />
                <span className="relative flex h-7 w-7 items-center justify-center rounded-full bg-[var(--tenant-primary)] shadow-sm">
                    <SalemMark className="h-4 w-4" />
                    {report && <span className="absolute -top-0.5 -end-0.5 h-2.5 w-2.5 rounded-full border-2 border-[var(--surface-primary)] bg-amber-400" />}
                </span>
                <span className="relative hidden sm:inline">
                    {report ? t('salem_launcher.summarize', { name }) : t('salem_launcher.ask', { name })}
                </span>
            </button>

            {open && (
                <div
                    role="dialog"
                    aria-label={name}
                    className="fixed top-[4.5rem] end-3 sm:end-6 z-50 flex h-[min(36rem,calc(100vh-6rem))] w-[calc(100vw-1.5rem)] sm:w-[25rem] flex-col overflow-hidden rounded-2xl shadow-2xl ring-1 ring-black/5 animate-[salem-pop_.18s_ease-out]"
                >
                    <style>{'@keyframes salem-pop{from{opacity:0;transform:translateY(-6px) scale(.98)}to{opacity:1;transform:none}}'}</style>
                    <div className="h-1 shrink-0 bg-gradient-to-r from-[var(--tenant-primary)] to-amber-400" />
                    {report && (
                        <div className="flex shrink-0 items-center gap-2 border-b border-[var(--border-default)] bg-[var(--surface-secondary)] px-3 py-2 text-xs">
                            <BarChart3 className="h-4 w-4 shrink-0 text-[var(--tenant-primary)]" />
                            <span className="min-w-0 flex-1 truncate font-semibold text-[var(--text-primary)]">
                                {t('salem_launcher.context', { section: report.label })}
                            </span>
                            <button type="button" onClick={summarize} disabled={!config.ready}
                                className="inline-flex items-center gap-1 rounded-full bg-[var(--surface-primary)] px-2.5 py-1 font-semibold text-[var(--tenant-primary)] ring-1 ring-[var(--border-default)] hover:ring-[var(--tenant-primary)]/40 disabled:opacity-50">
                                <RefreshCw className="h-3 w-3" /> {t('salem_launcher.resummarize')}
                            </button>
                        </div>
                    )}
                    <div className="min-h-0 flex-1 [&>aside]:rounded-none [&>aside]:border-0">
                        <SalemSidePanel config={config} onClose={() => setOpen(false)} request={request} />
                    </div>
                </div>
            )}
        </>
    );
};

export default SalemLauncher;
