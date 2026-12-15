import React from 'react';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import {
    Car,
    CheckCircle2,
    Clock,
    Eye,
    ExternalLink,
    Globe,
    Mail,
    MessageCircle,
    MousePointerClick,
    Monitor,
    Phone,
    Route as RouteIcon,
    Smartphone,
    Tablet,
    UserCheck,
} from 'lucide-react';
import { apiClient } from '../../api/client';
import { Modal } from '../../../shared/components/ui/Modal';

export interface JourneyVisitor {
    id: number;
    uuid: string;
    name: string | null;
    phone: string | null;
    email: string | null;
    lead: { id: number; client_name: string; client_phone: string; status: string } | null;
    first_channel: string | null;
    last_channel: string | null;
    first_utm_campaign: string | null;
    landing_page: string | null;
    device: string | null;
    browser: string | null;
    os: string | null;
    country: string | null;
    consent: { analytics: boolean; marketing: boolean };
    sessions_count: number;
    pageviews_count: number;
    events_count: number;
    first_seen_at: string | null;
    last_seen_at: string | null;
}

export interface JourneySession {
    id: number;
    channel: string | null;
    utm_source: string | null;
    utm_medium: string | null;
    utm_campaign: string | null;
    referrer: string | null;
    landing_page: string | null;
    exit_page: string | null;
    device: string | null;
    pageviews: number;
    events_count: number;
    duration_seconds: number;
    started_at: string | null;
}

export interface JourneyEvent {
    id: number;
    session_id: number | null;
    type: string;
    name: string | null;
    path: string | null;
    title: string | null;
    properties: Record<string, string | number | boolean | null> | null;
    created_at: string | null;
}

export interface JourneyPayload {
    visitors: JourneyVisitor[];
    sessions: JourneySession[];
    events: JourneyEvent[];
}

const EVENT_ICONS: Record<string, React.ComponentType<{ className?: string }>> = {
    page_view: Eye,
    car_view: Car,
    call_click: Phone,
    whatsapp_click: MessageCircle,
    email_click: Mail,
    outbound_click: ExternalLink,
    lead_created: UserCheck,
    booking_created: CheckCircle2,
    identified: UserCheck,
};

const EVENT_TONES: Record<string, string> = {
    lead_created: 'bg-emerald-100 text-emerald-700',
    booking_created: 'bg-emerald-100 text-emerald-700',
    whatsapp_click: 'bg-green-100 text-green-700',
    call_click: 'bg-sky-100 text-sky-700',
    car_view: 'bg-amber-100 text-amber-700',
};

export const DeviceIcon: React.FC<{ device: string | null; className?: string }> = ({ device, className = 'h-3.5 w-3.5' }) => {
    if (device === 'mobile') return <Smartphone className={className} />;
    if (device === 'tablet') return <Tablet className={className} />;
    return <Monitor className={className} />;
};

export const useDateFormatter = () => {
    const { i18n } = useTranslation('admin');
    const locale = i18n.language === 'en' ? 'en-US' : 'ar-EG';
    return (value: string | null, withTime = true): string =>
        value ? new Date(value).toLocaleString(locale, withTime ? { dateStyle: 'medium', timeStyle: 'short' } : { dateStyle: 'medium' }) : '—';
};

export const useDuration = () => {
    const { t } = useTranslation('admin');
    return (seconds: number): string => t('visitors.duration', { m: Math.floor(seconds / 60), s: seconds % 60 });
};

/** Visitor profile(s), visits and the full event timeline. */
export const VisitorJourney: React.FC<{ data: JourneyPayload }> = ({ data }) => {
    const { t } = useTranslation('admin');
    const formatDate = useDateFormatter();
    const formatDuration = useDuration();

    if (data.visitors.length === 0) {
        return <p className="py-8 text-center text-xs text-[var(--text-muted)]">{t('visitors.journey_empty')}</p>;
    }

    const sessionsById = new Map(data.sessions.map((s) => [s.id, s]));
    let lastSession: number | null | undefined;

    return (
        <div className="space-y-5">
            {data.visitors.map((v) => (
                <div key={v.id} className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    {[
                        { label: t('visitors.col_first_source'), value: v.first_channel ?? '—', hint: v.first_utm_campaign },
                        { label: t('visitors.kpi_sessions'), value: v.sessions_count, hint: t('visitors.activity', { sessions: v.sessions_count, pages: v.pageviews_count }) },
                        { label: t('visitors.devices_title'), value: `${t(`visitors.devices.${v.device ?? 'desktop'}`)}`, hint: [v.os, v.browser, v.country].filter(Boolean).join(' · ') },
                        { label: t('visitors.col_last_seen'), value: formatDate(v.last_seen_at, false), hint: t('visitors.consent_status', { analytics: v.consent.analytics ? t('visitors.yes') : t('visitors.no'), marketing: v.consent.marketing ? t('visitors.yes') : t('visitors.no') }) },
                    ].map((card) => (
                        <div key={card.label} className="rounded-xl border border-[var(--border-default)] bg-[var(--surface-secondary)] p-3">
                            <p className="text-[10px] font-semibold text-[var(--text-muted)]">{card.label}</p>
                            <p className="mt-0.5 truncate text-sm font-bold text-[var(--text-primary)]">{card.value}</p>
                            {card.hint && <p className="mt-0.5 truncate text-[10px] text-[var(--text-muted)]">{card.hint}</p>}
                        </div>
                    ))}
                </div>
            ))}

            <div>
                <h4 className="mb-2 flex items-center gap-1.5 text-xs font-bold text-[var(--text-primary)]">
                    <RouteIcon className="h-3.5 w-3.5" /> {t('visitors.timeline_title')}
                </h4>
                <ol className="relative space-y-1 border-s border-[var(--border-default)] ps-4">
                    {data.events.map((event) => {
                        const Icon = EVENT_ICONS[event.type] ?? MousePointerClick;
                        const session = event.session_id ? sessionsById.get(event.session_id) : undefined;
                        const newSession = event.session_id !== lastSession;
                        lastSession = event.session_id;

                        return (
                            <React.Fragment key={event.id}>
                                {newSession && session && (
                                    <li className="-ms-4 pt-3 pb-1">
                                        <div className="flex flex-wrap items-center gap-1.5 rounded-lg bg-[var(--surface-secondary)] px-2.5 py-1.5 text-[11px] text-[var(--text-secondary)]">
                                            <Globe className="h-3 w-3" />
                                            <span className="font-bold text-[var(--text-primary)]">{session.channel ?? '—'}</span>
                                            {session.utm_campaign && <span className="rounded bg-amber-100 px-1.5 text-amber-800">{session.utm_campaign}</span>}
                                            <span>· {formatDate(session.started_at)}</span>
                                            <span className="inline-flex items-center gap-1">· <Clock className="h-3 w-3" /> {formatDuration(session.duration_seconds)}</span>
                                            <span className="inline-flex items-center gap-1">· <DeviceIcon device={session.device} className="h-3 w-3" /></span>
                                        </div>
                                    </li>
                                )}
                                <li className="relative flex items-start gap-2 py-1">
                                    <span className={`absolute -start-[1.55rem] mt-0.5 flex h-5 w-5 items-center justify-center rounded-full ${EVENT_TONES[event.type] ?? 'bg-slate-100 text-slate-600'}`}>
                                        <Icon className="h-3 w-3" />
                                    </span>
                                    <div className="min-w-0 flex-1 text-xs">
                                        <span className="font-semibold text-[var(--text-primary)]">
                                            {t(`visitors.event_types.${event.type}`, { defaultValue: event.type })}
                                        </span>
                                        {event.name && event.type !== 'page_view' && <span className="text-[var(--text-secondary)]"> · {event.name}</span>}
                                        {event.path && (
                                            <span className="ms-1 font-mono text-[10px] text-[var(--text-muted)]" dir="ltr">{event.path}</span>
                                        )}
                                        {event.title && event.type === 'page_view' && (
                                            <span className="block truncate text-[10px] text-[var(--text-muted)]">{event.title}</span>
                                        )}
                                    </div>
                                    <time className="shrink-0 text-[10px] text-[var(--text-muted)]">{formatDate(event.created_at)}</time>
                                </li>
                            </React.Fragment>
                        );
                    })}
                </ol>
            </div>
        </div>
    );
};

/** "Website journey" of a CRM lead (Leads page). */
export const LeadJourneyModal: React.FC<{ lead: { id: number; client_name: string } | null; onClose: () => void }> = ({ lead, onClose }) => {
    const { t } = useTranslation('admin');

    const { data, isLoading } = useQuery({
        queryKey: ['admin', 'visitor-tracking', 'lead-journey', lead?.id],
        queryFn: async (): Promise<JourneyPayload> => (await apiClient.get(`/modules/visitor-tracking/leads/${lead?.id}/journey`)).data.data,
        enabled: lead !== null,
    });

    return (
        <Modal isOpen={lead !== null} onClose={onClose} title={t('visitors.journey_title')} subtitle={lead?.client_name} icon={RouteIcon} size="2xl"
            secondaryAction={{ label: t('common.close'), onClick: onClose }}>
            {isLoading || !data ? (
                <p className="py-8 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</p>
            ) : (
                <div className="max-h-[65vh] overflow-y-auto pe-1">
                    <VisitorJourney data={data} />
                </div>
            )}
        </Modal>
    );
};
