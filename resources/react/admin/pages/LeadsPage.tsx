import React, { useEffect, useState } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { apiClient } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { Pagination } from '../../shared/components/ui/Pagination';
import { useDebouncedValue } from '../../shared/hooks/useDebouncedValue';
import { StatusBadge } from '../../shared/components/ui/StatusBadge';
import { Modal } from '../../shared/components/ui/Modal';
import { Search, Phone, Mail, StickyNote, Trash2, Plus, UserPlus, Users, Sparkles, Route as RouteIcon } from 'lucide-react';
import { LeadJourneyModal } from '../components/visitor-tracking/VisitorJourney';
import { SalemSidePanel } from '../components/salem/SalemSidePanel';
import { useSalemConfig } from '../components/salem/SalemChat';

interface LeadNote {
    id: number;
    body: string;
    source: string;
    employee_id: number | null;
    employee_name: string | null;
    created_at: string;
}

/** Every note on a lead (manual + WhatsApp), with a quick add box. */
const LeadNotesModal: React.FC<{ lead: { id: number; client_name: string } | null; onClose: () => void }> = ({ lead, onClose }) => {
    const { t, i18n } = useTranslation('admin');
    const queryClient = useQueryClient();
    const { user, hasRole } = useAuth();
    const isAdmin = user?.role === 'admin' || hasRole('admin');
    const [body, setBody] = useState('');
    const [error, setError] = useState<string | null>(null);
    const key = ['admin', 'leads', 'notes', lead?.id];

    const NOTE_SOURCE_LABELS: Record<string, string> = {
        manual: t('leads.source_manual'),
        whatsapp: t('leads.source_whatsapp'),
    };

    const { data: notes = [], isLoading } = useQuery({
        queryKey: key,
        queryFn: async (): Promise<LeadNote[]> => (await apiClient.get(`/leads/${lead?.id}/notes`)).data.data,
        enabled: lead !== null,
    });

    const onError = (e: unknown) => setError((e as any)?.response?.data?.message || 'حدث خطأ');
    const add = useMutation({
        mutationFn: async () => (await apiClient.post(`/leads/${lead?.id}/notes`, { body })).data,
        onSuccess: () => {
            setBody('');
            setError(null);
            queryClient.invalidateQueries({ queryKey: key });
        },
        onError,
    });
    const remove = useMutation({
        mutationFn: async (id: number) => (await apiClient.delete(`/leads/${lead?.id}/notes/${id}`)).data,
        onSuccess: () => queryClient.invalidateQueries({ queryKey: key }),
        onError,
    });

    return (
        <Modal isOpen={lead !== null} onClose={onClose} title={t('leads.notes_title', { name: lead?.client_name ?? '' })} icon={StickyNote} size="lg"
            primaryAction={{ label: t('leads.add_note'), onClick: () => add.mutate(), loading: add.isPending, disabled: !body.trim() }}
            secondaryAction={{ label: t('common.close'), onClick: onClose }}>
            <div className="space-y-3">
                <textarea rows={3} value={body} onChange={(e) => setBody(e.target.value)} maxLength={2000} placeholder={t('leads.note_ph')}
                    className="w-full resize-none rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]" />
                {error && <p className="text-xs text-rose-700">{error}</p>}
                <div className="max-h-80 overflow-y-auto space-y-2">
                    {isLoading && <p className="text-center text-xs text-[var(--text-muted)] py-4">{t('common.loading')}</p>}
                    {!isLoading && notes.length === 0 && <p className="text-center text-xs text-[var(--text-muted)] py-4">{t('leads.no_notes')}</p>}
                    {notes.map((n) => (
                        <div key={n.id} className="rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-xs">
                            <p className="whitespace-pre-wrap text-amber-950">{n.body}</p>
                            <div className="mt-1 flex items-center gap-1 text-[10px] text-amber-700">
                                <span>{n.employee_name ?? t('leads.system')} · {NOTE_SOURCE_LABELS[n.source] ?? n.source} · {new Date(n.created_at).toLocaleString(i18n.language === 'en' ? 'en-US' : 'ar-EG', { dateStyle: 'short', timeStyle: 'short' })}</span>
                                {(isAdmin || n.employee_id === user?.id) && (
                                    <button onClick={() => remove.mutate(n.id)} className="ms-auto hover:text-rose-600" aria-label={t('leads.delete_note')}><Trash2 className="h-3 w-3" /></button>
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            </div>
        </Modal>
    );
};

const LEAD_STATUS_OPTIONS = ['new', 'contacted', 'interested', 'negotiation', 'converted', 'lost'] as const;

const CreateLeadModal: React.FC<{ isOpen: boolean; onClose: () => void }> = ({ isOpen, onClose }) => {
    const { t, i18n } = useTranslation('admin');
    const isEn = i18n.language === 'en';
    const queryClient = useQueryClient();
    const today = new Date().toISOString().slice(0, 10);

    const [clientName, setClientName] = useState('');
    const [clientPhone, setClientPhone] = useState('');
    const [clientEmail, setClientEmail] = useState('');
    const [contactSourceId, setContactSourceId] = useState('');
    const [status, setStatus] = useState<string>('new');
    const [startedAt, setStartedAt] = useState(today);
    const [carId, setCarId] = useState('');
    const [assignedTo, setAssignedTo] = useState('');
    const [statusDetails, setStatusDetails] = useState('');
    const [error, setError] = useState<string | null>(null);

    const { data: sources = [] } = useQuery({
        queryKey: ['admin', 'lead-sources', 'all'],
        queryFn: async () => (await apiClient.get('/leads/sources')).data?.data ?? [],
        enabled: isOpen,
        staleTime: 5 * 60 * 1000,
    });

    const { data: cars = [] } = useQuery({
        queryKey: ['admin', 'cars', 'select-list'],
        queryFn: async () => (await apiClient.get('/cars?per_page=100')).data?.data ?? [],
        enabled: isOpen,
        staleTime: 5 * 60 * 1000,
    });

    const { data: employees = [] } = useQuery({
        queryKey: ['admin', 'employees', 'all'],
        queryFn: async () => (await apiClient.get('/employees?all=true')).data?.data ?? [],
        enabled: isOpen,
        staleTime: 5 * 60 * 1000,
    });

    const resetForm = () => {
        setClientName('');
        setClientPhone('');
        setClientEmail('');
        setContactSourceId('');
        setStatus('new');
        setStartedAt(new Date().toISOString().slice(0, 10));
        setCarId('');
        setAssignedTo('');
        setStatusDetails('');
        setError(null);
    };

    const createLead = useMutation({
        mutationFn: async () => {
            const payload: Record<string, any> = {
                client_name: clientName.trim(),
                contact_source_id: Number(contactSourceId),
                status,
                started_at: startedAt,
            };
            if (clientPhone.trim()) payload.client_phone = clientPhone.trim();
            if (clientEmail.trim()) payload.client_email = clientEmail.trim();
            if (carId) payload.car_id = Number(carId);
            if (assignedTo) payload.assigned_to = Number(assignedTo);
            if (statusDetails.trim()) payload.status_details = statusDetails.trim();
            return (await apiClient.post('/leads', payload)).data;
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['admin', 'leads'] });
            resetForm();
            onClose();
        },
        onError: (e: any) => {
            const errors = e?.response?.data?.errors;
            const firstErr = errors ? Object.values(errors).flat()[0] : null;
            setError((firstErr as string) || e?.response?.data?.message || t('common.error'));
        },
    });

    const canSubmit = clientName.trim().length > 0 && contactSourceId !== '' && startedAt !== '';

    return (
        <Modal
            isOpen={isOpen}
            onClose={() => { resetForm(); onClose(); }}
            title={t('leads.create_title')}
            subtitle={t('leads.create_subtitle')}
            icon={UserPlus}
            size="lg"
            primaryAction={{
                label: t('leads.create_btn'),
                onClick: () => createLead.mutate(),
                loading: createLead.isPending,
                disabled: !canSubmit,
            }}
            secondaryAction={{
                label: t('common.cancel'),
                onClick: () => { resetForm(); onClose(); },
            }}
        >
            <div className="space-y-4">
                {error && (
                    <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                        {error}
                    </div>
                )}

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label className="block text-xs font-semibold text-[var(--text-secondary)] mb-1">{t('leads.field_name')}</label>
                        <input
                            type="text"
                            value={clientName}
                            onChange={(e) => setClientName(e.target.value)}
                            maxLength={200}
                            className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[var(--text-secondary)] mb-1">{t('leads.field_phone')}</label>
                        <input
                            type="text"
                            dir="ltr"
                            value={clientPhone}
                            onChange={(e) => setClientPhone(e.target.value)}
                            maxLength={40}
                            placeholder="05xxxxxxxx"
                            className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[var(--text-secondary)] mb-1">{t('leads.field_email')}</label>
                        <input
                            type="email"
                            dir="ltr"
                            value={clientEmail}
                            onChange={(e) => setClientEmail(e.target.value)}
                            maxLength={200}
                            className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[var(--text-secondary)] mb-1">{t('leads.field_source')}</label>
                        <select
                            value={contactSourceId}
                            onChange={(e) => setContactSourceId(e.target.value)}
                            className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]"
                        >
                            <option value="">{t('leads.select_source')}</option>
                            {sources.map((src: any) => (
                                <option key={src.id} value={src.id}>{src.name}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[var(--text-secondary)] mb-1">{t('leads.field_status')}</label>
                        <select
                            value={status}
                            onChange={(e) => setStatus(e.target.value)}
                            className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]"
                        >
                            {LEAD_STATUS_OPTIONS.map((st) => (
                                <option key={st} value={st}>{t(`leads.status_${st}`)}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[var(--text-secondary)] mb-1">{t('leads.field_started_at')}</label>
                        <input
                            type="date"
                            value={startedAt}
                            onChange={(e) => setStartedAt(e.target.value)}
                            className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[var(--text-secondary)] mb-1">{t('leads.field_car')}</label>
                        <select
                            value={carId}
                            onChange={(e) => setCarId(e.target.value)}
                            className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]"
                        >
                            <option value="">{t('leads.select_car')}</option>
                            {cars.map((car: any) => {
                                const label = isEn ? (car.name_translations?.en || car.name) : (car.name_translations?.ar || car.name);
                                return <option key={car.id} value={car.id}>{label} {car.year ? `(${car.year})` : ''}</option>;
                            })}
                        </select>
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[var(--text-secondary)] mb-1">{t('leads.field_assigned')}</label>
                        <select
                            value={assignedTo}
                            onChange={(e) => setAssignedTo(e.target.value)}
                            className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]"
                        >
                            <option value="">{t('leads.select_employee')}</option>
                            {employees.map((emp: any) => (
                                <option key={emp.id} value={emp.id}>{emp.name}</option>
                            ))}
                        </select>
                    </div>
                </div>

                <div>
                    <label className="block text-xs font-semibold text-[var(--text-secondary)] mb-1">{t('leads.field_details')}</label>
                    <textarea
                        rows={3}
                        value={statusDetails}
                        onChange={(e) => setStatusDetails(e.target.value)}
                        maxLength={5000}
                        placeholder={t('leads.note_ph')}
                        className="w-full resize-none rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm focus:outline-hidden focus:border-[var(--tenant-primary)]"
                    />
                </div>
            </div>
        </Modal>
    );
};

const SALEM_PANEL_KEY = 'admin.leads.salem_panel';

/** Two-letter avatar from the client's name (Arabic or Latin). */
const initials = (name: string): string =>
    (name || '?')
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part.charAt(0))
        .join('')
        .toUpperCase();

const AVATAR_TONES = ['bg-sky-100 text-sky-800', 'bg-emerald-100 text-emerald-800', 'bg-amber-100 text-amber-800', 'bg-violet-100 text-violet-800', 'bg-rose-100 text-rose-800'];

export const LeadsPage: React.FC = () => {
    const { t, i18n } = useTranslation('admin');
    const [searchParams] = useSearchParams();
    const [search, setSearch] = useState(() => searchParams.get('search') ?? '');
    const [page, setPage] = useState(1);
    const [notesLead, setNotesLead] = useState<{ id: number; client_name: string } | null>(null);
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [journeyLead, setJourneyLead] = useState<{ id: number; client_name: string } | null>(null);
    const [isSalemOpen, setIsSalemOpen] = useState(() => localStorage.getItem(SALEM_PANEL_KEY) !== 'closed');
    const [salemRequest, setSalemRequest] = useState<{ id: number; text: string } | null>(null);
    const debouncedSearch = useDebouncedValue(search, 300);

    // Links such as Salem's lead card (/admin/leads?search=…) also work while this page is already open.
    const searchParam = searchParams.get('search');
    useEffect(() => {
        if (searchParam !== null) {
            setSearch(searchParam);
            setPage(1);
        }
    }, [searchParam]);

    // Same query key as AdminLayout / ModulesPage: module-dependent buttons follow the module state.
    const { data: modules } = useQuery({
        queryKey: ['admin', 'modules'],
        queryFn: async () => (await apiClient.get('/modules')).data?.data,
        staleTime: 1000 * 60 * 5,
        retry: false,
    });
    const isModuleEnabled = (key: string) => Array.isArray(modules) && modules.some((m: any) => m.key === key && m.enabled);
    const isVisitorTrackingEnabled = isModuleEnabled('visitor-tracking');

    const { data: salemConfig } = useSalemConfig(isModuleEnabled('ai-assistant'));
    const canUseSalem = !!salemConfig?.available;
    const showSalem = canUseSalem && isSalemOpen;
    const salemName = i18n.language === 'en' ? 'Salem' : salemConfig?.name;

    const toggleSalem = (open: boolean) => {
        setIsSalemOpen(open);
        localStorage.setItem(SALEM_PANEL_KEY, open ? 'open' : 'closed');
    };

    const askSalemAbout = (lead: { id: number; client_name: string }) => {
        toggleSalem(true);
        setSalemRequest({ id: Date.now(), text: t('leads.salem_lead_prompt', { name: lead.client_name, id: lead.id }) });
    };

    const { data: leadsResponse, isLoading, isFetching } = useQuery({
        queryKey: ['admin', 'leads', { page, search: debouncedSearch }],
        queryFn: async () => {
            const res = await apiClient.get('/leads', {
                params: { page, search: debouncedSearch || undefined },
            });
            return res.data;
        },
        placeholderData: keepPreviousData,
    });

    const leads = leadsResponse?.data || [];
    const meta = leadsResponse?.meta;
    const total: number = meta?.total ?? leads.length;

    return (
        <div className="flex items-start gap-4">
            {/* سالم side panel: docked on wide screens, a drawer on small ones */}
            {showSalem && salemConfig && (
                <>
                    <div className="fixed inset-0 z-40 bg-black/30 lg:hidden" onClick={() => toggleSalem(false)} />
                    <div className="fixed inset-y-0 start-0 z-50 w-[22rem] max-w-[92vw] p-2 lg:static lg:z-auto lg:w-[21rem] lg:max-w-none lg:shrink-0 lg:p-0 lg:sticky lg:top-0 lg:h-[calc(100vh-8rem)]">
                        <SalemSidePanel config={salemConfig} onClose={() => toggleSalem(false)} onCreateLead={() => setIsCreateOpen(true)} request={salemRequest} />
                    </div>
                </>
            )}

            <section className="min-w-0 flex-1 overflow-hidden rounded-[var(--radius-lg)] border border-[var(--border-default)] bg-[var(--surface-primary)] shadow-[var(--shadow-xs)]">
                {/* Title bar */}
                <div className="flex flex-wrap items-center gap-3 px-5 pt-4 pb-3">
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-bold text-[var(--text-primary)]">{t('leads.page_title')}</h1>
                        <span className="rounded-full bg-[var(--surface-secondary)] px-2 py-0.5 text-[11px] font-semibold text-[var(--text-secondary)]">{total}</span>
                    </div>
                    <div className="ms-auto flex items-center gap-2">
                        {canUseSalem && !isSalemOpen && (
                            <button type="button" onClick={() => toggleSalem(true)}
                                className="inline-flex items-center gap-1.5 rounded-full border border-[var(--border-default)] px-3 py-1.5 text-xs font-semibold text-[var(--text-primary)] hover:border-[var(--tenant-primary)] hover:bg-[var(--surface-secondary)]">
                                <Sparkles className="h-3.5 w-3.5 text-[var(--tenant-primary)]" /> {t('leads.ask_salem', { name: salemName })}
                            </button>
                        )}
                        <button type="button" onClick={() => setIsCreateOpen(true)}
                            className="inline-flex items-center gap-1.5 rounded-full bg-[var(--tenant-primary)] px-4 py-1.5 text-xs font-bold text-white shadow-xs hover:brightness-110">
                            <Plus className="h-4 w-4" /> {t('leads.add_lead')}
                        </button>
                    </div>
                </div>

                {/* View tab */}
                <div className="border-b border-[var(--border-default)] px-5">
                    <span className="inline-flex items-center gap-1.5 border-b-2 border-[var(--tenant-primary)] px-1 pb-2 text-xs font-semibold text-[var(--text-primary)]">
                        <Users className="h-3.5 w-3.5" /> {t('leads.all_leads')}
                    </span>
                </div>

                {/* Toolbar */}
                <div className="flex flex-wrap items-center gap-2 px-5 py-3">
                    <div className="relative w-full sm:w-72">
                        <Search className="absolute start-3 top-2 h-4 w-4 text-[var(--text-muted)]" />
                        <input
                            type="text"
                            placeholder={t('leads.search_ph')}
                            value={search}
                            onChange={(e) => {
                                setSearch(e.target.value);
                                setPage(1);
                            }}
                            className="w-full rounded-full border border-[var(--border-default)] bg-[var(--surface-primary)] py-1.5 ps-9 pe-3 text-xs text-[var(--text-primary)] focus:border-[var(--tenant-primary)] focus:outline-hidden"
                        />
                    </div>
                    {isFetching && !isLoading && <span className="h-3.5 w-3.5 animate-spin rounded-full border-2 border-[var(--tenant-primary)] border-t-transparent" />}
                </div>

                {/* Table */}
                {isLoading ? (
                    <div className="flex justify-center py-20">
                        <div className="h-8 w-8 animate-spin rounded-full border-b-2 border-[var(--tenant-primary)]"></div>
                    </div>
                ) : leads.length === 0 ? (
                    <div className="py-16 text-center text-xs text-[var(--text-muted)]">{t('leads.no_leads')}</div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-start text-xs">
                            <thead className="whitespace-nowrap border-y border-[var(--border-default)] bg-[var(--surface-secondary)] font-semibold text-[var(--text-secondary)]">
                                <tr>
                                    <th className="px-5 py-2.5 text-start">{t('leads.col_name')}</th>
                                    <th className="px-3 py-2.5 text-start">{t('leads.col_contact')}</th>
                                    <th className="px-3 py-2.5 text-start">{t('leads.col_source')}</th>
                                    <th className="px-3 py-2.5 text-start">{t('leads.col_status')}</th>
                                    <th className="px-3 py-2.5 text-start">{t('leads.col_assigned')}</th>
                                    <th className="px-3 py-2.5 text-start">{t('leads.col_date')}</th>
                                    <th className="px-3 py-2.5" aria-label={t('leads.col_notes')} />
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[var(--border-default)] text-[var(--text-secondary)]">
                                {leads.map((lead: any) => (
                                    <tr key={lead.id} className="group transition-colors hover:bg-[var(--surface-secondary)]/60">
                                        <td className="max-w-[15rem] px-5 py-2.5">
                                            <div className="flex items-center gap-2.5">
                                                <span className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-[11px] font-bold ${AVATAR_TONES[lead.id % AVATAR_TONES.length]}`}>
                                                    {initials(lead.client_name)}
                                                </span>
                                                <button type="button" onClick={() => setNotesLead({ id: lead.id, client_name: lead.client_name })}
                                                    title={lead.client_name}
                                                    className="min-w-0 truncate text-start font-semibold text-[var(--tenant-primary)] hover:underline">
                                                    {lead.client_name}
                                                </button>
                                            </div>
                                        </td>
                                        <td className="max-w-[13rem] px-3 py-2.5">
                                            {lead.client_phone ? (
                                                <a href={`tel:${lead.client_phone}`} className="flex items-center gap-1.5 whitespace-nowrap text-[var(--text-primary)] hover:text-[var(--tenant-primary)]">
                                                    <Phone className="h-3.5 w-3.5 shrink-0 text-[var(--text-muted)]" />
                                                    <span dir="ltr">{lead.client_phone}</span>
                                                </a>
                                            ) : <span className="text-[var(--text-muted)]">--</span>}
                                            {lead.client_email && (
                                                <a href={`mailto:${lead.client_email}`} title={lead.client_email}
                                                    className="mt-0.5 flex items-center gap-1.5 text-[11px] text-[var(--text-muted)] hover:text-[var(--tenant-primary)]">
                                                    <Mail className="h-3 w-3 shrink-0" />
                                                    <span className="truncate" dir="ltr">{lead.client_email}</span>
                                                </a>
                                            )}
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <span title={lead.contact_source?.name || t('leads.default_source')}
                                                className="inline-block max-w-[9rem] truncate whitespace-nowrap rounded-full border border-[var(--border-default)] bg-[var(--surface-secondary)] px-2 py-0.5 align-middle text-[11px] font-medium text-[var(--text-secondary)]">
                                                {lead.contact_source?.name || t('leads.default_source')}
                                            </span>
                                        </td>
                                        <td className="whitespace-nowrap px-3 py-2.5">
                                            <StatusBadge status={lead.status} label={lead.status_label || lead.status} />
                                        </td>
                                        <td className="max-w-[9rem] px-3 py-2.5">
                                            {lead.assigned_to?.name ? (
                                                <span className="flex items-center gap-1.5" title={lead.assigned_to.name}>
                                                    <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-[var(--surface-secondary)] text-[9px] font-bold text-[var(--text-secondary)]">
                                                        {initials(lead.assigned_to.name)}
                                                    </span>
                                                    <span className="truncate">{lead.assigned_to.name}</span>
                                                </span>
                                            ) : <span className="whitespace-nowrap text-[var(--text-muted)]">{t('leads.unassigned')}</span>}
                                        </td>
                                        <td className="whitespace-nowrap px-3 py-2.5 text-[11px] text-[var(--text-muted)]">{lead.started_at || lead.created_at?.slice(0, 10)}</td>
                                        <td className="px-3 py-2.5">
                                            <div className="flex items-center justify-end gap-1">
                                                {canUseSalem && salemConfig?.ready && (
                                                    <button type="button" onClick={() => askSalemAbout(lead)}
                                                        title={t('leads.ask_salem_about', { name: salemName })} aria-label={t('leads.ask_salem_about', { name: salemName })}
                                                        className="rounded-md p-1.5 text-[var(--text-muted)] hover:bg-[var(--tenant-primary)]/10 hover:text-[var(--tenant-primary)]">
                                                        <Sparkles className="h-4 w-4" />
                                                    </button>
                                                )}
                                                <button type="button" onClick={() => setNotesLead({ id: lead.id, client_name: lead.client_name })}
                                                    title={t('leads.view_notes')} aria-label={t('leads.view_notes')}
                                                    className="rounded-md p-1.5 text-[var(--text-muted)] hover:bg-amber-50 hover:text-amber-700">
                                                    <StickyNote className="h-4 w-4" />
                                                </button>
                                                {isVisitorTrackingEnabled && (
                                                    <button type="button" onClick={() => setJourneyLead({ id: lead.id, client_name: lead.client_name })}
                                                        title={t('visitors.view_journey')} aria-label={t('visitors.view_journey')}
                                                        className="rounded-md p-1.5 text-[var(--text-muted)] hover:bg-sky-50 hover:text-sky-700">
                                                        <RouteIcon className="h-4 w-4" />
                                                    </button>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {/* Footer */}
                <div className="flex flex-wrap items-center gap-3 border-t border-[var(--border-default)] px-5 py-3">
                    <span className="rounded-full border border-[var(--border-default)] px-3 py-1 text-[11px] font-semibold text-[var(--text-secondary)]">
                        {t('leads.count', { count: total })}
                    </span>
                    {(meta?.last_page ?? 1) > 1 && (
                        <div className="ms-auto">
                            <Pagination currentPage={meta?.current_page ?? page} lastPage={meta?.last_page ?? 1} onPageChange={setPage} />
                        </div>
                    )}
                </div>
            </section>

            <LeadNotesModal lead={notesLead} onClose={() => setNotesLead(null)} />
            {isVisitorTrackingEnabled && <LeadJourneyModal lead={journeyLead} onClose={() => setJourneyLead(null)} />}
            <CreateLeadModal isOpen={isCreateOpen} onClose={() => setIsCreateOpen(false)} />
        </div>
    );
};
