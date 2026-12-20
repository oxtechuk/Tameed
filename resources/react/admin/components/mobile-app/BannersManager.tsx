import React, { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { ArrowDown, ArrowUp, Eye, ImagePlus, MousePointerClick, Pencil, Plus, Trash2 } from 'lucide-react';
import { apiClient } from '../../api/client';
import { Card } from '../../../shared/components/ui/Card';
import { Button } from '../../../shared/components/ui/Button';
import { Modal } from '../../../shared/components/ui/Modal';
import { useConfirm } from '../../../shared/components/ui/ConfirmDialog';
import { MOBILE_BASE, errorText, fieldClass, moveItem, toLocalInput, type BannersPayload, type MobileBanner } from './shared';

const QUERY_KEY = ['admin', 'mobile-app', 'banners'];

interface Draft {
    id: number | null;
    type: 'slider' | 'banner';
    placement: string;
    title_ar: string;
    title_en: string;
    subtitle_ar: string;
    subtitle_en: string;
    action_type: string;
    action_value: string;
    is_active: boolean;
    starts_at: string;
    ends_at: string;
    image: File | null;
    image_en: File | null;
    remove_image_en: boolean;
    preview: string | null;
    preview_en: string | null;
}

const emptyDraft = (type: 'slider' | 'banner'): Draft => ({
    id: null,
    type,
    placement: type === 'slider' ? 'home' : 'home_middle',
    title_ar: '',
    title_en: '',
    subtitle_ar: '',
    subtitle_en: '',
    action_type: 'none',
    action_value: '',
    is_active: true,
    starts_at: '',
    ends_at: '',
    image: null,
    image_en: null,
    remove_image_en: false,
    preview: null,
    preview_en: null,
});

const fromBanner = (banner: MobileBanner): Draft => ({
    id: banner.id,
    type: banner.type,
    placement: banner.placement,
    title_ar: banner.title?.ar ?? '',
    title_en: banner.title?.en ?? '',
    subtitle_ar: banner.subtitle?.ar ?? '',
    subtitle_en: banner.subtitle?.en ?? '',
    action_type: banner.action_type,
    action_value: banner.action_value ?? '',
    is_active: banner.is_active,
    starts_at: toLocalInput(banner.starts_at),
    ends_at: toLocalInput(banner.ends_at),
    image: null,
    image_en: null,
    remove_image_en: false,
    preview: banner.image,
    preview_en: banner.image_en,
});

const BannerForm: React.FC<{ draft: Draft; payload: BannersPayload; onChange: (draft: Draft) => void }> = ({ draft, payload, onChange }) => {
    const { t } = useTranslation('admin');
    const set = <K extends keyof Draft>(key: K, value: Draft[K]) => onChange({ ...draft, [key]: value });

    const pickImage = (key: 'image' | 'image_en', file: File | null) => {
        const previewKey = key === 'image' ? 'preview' : 'preview_en';
        onChange({ ...draft, [key]: file, [previewKey]: file ? URL.createObjectURL(file) : draft[previewKey], ...(key === 'image_en' ? { remove_image_en: false } : {}) });
    };

    return (
        <div className="space-y-4">
            <div className="grid gap-4 md:grid-cols-2">
                {(['image', 'image_en'] as const).map((key) => {
                    const preview = key === 'image' ? draft.preview : draft.remove_image_en ? null : draft.preview_en;
                    return (
                        <div key={key} className="space-y-1.5">
                            <p className="text-xs font-semibold text-[var(--text-secondary)]">{t(`mobile.banner_${key}`)}</p>
                            <label className="flex aspect-[2/1] cursor-pointer items-center justify-center overflow-hidden rounded-xl border-2 border-dashed border-[var(--border-default)] bg-[var(--surface-secondary)] hover:border-[var(--tenant-primary)]">
                                {preview ? (
                                    <img src={preview} alt="" className="h-full w-full object-cover" />
                                ) : (
                                    <span className="flex flex-col items-center gap-1 text-xs text-[var(--text-muted)]"><ImagePlus className="h-6 w-6" />{t('mobile.choose_image')}</span>
                                )}
                                <input type="file" accept="image/jpeg,image/png,image/webp" className="hidden" onChange={(e) => pickImage(key, e.target.files?.[0] ?? null)} />
                            </label>
                            {key === 'image_en' && draft.preview_en && !draft.remove_image_en && (
                                <button type="button" className="text-[11px] font-semibold text-rose-600" onClick={() => onChange({ ...draft, image_en: null, remove_image_en: true })}>
                                    {t('mobile.remove_image')}
                                </button>
                            )}
                        </div>
                    );
                })}
            </div>
            <p className="text-[11px] text-[var(--text-muted)]">{t(draft.type === 'slider' ? 'mobile.slider_size_hint' : 'mobile.banner_size_hint')}</p>

            <div className="grid gap-3 md:grid-cols-2">
                <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                    {t('mobile.banner_type')}
                    <select className={fieldClass} value={draft.type} onChange={(e) => set('type', e.target.value as Draft['type'])}>
                        {payload.types.map((type) => <option key={type} value={type}>{t(`mobile.type_${type}`)}</option>)}
                    </select>
                </label>
                <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                    {t('mobile.placement')}
                    <select className={fieldClass} value={draft.placement} onChange={(e) => set('placement', e.target.value)}>
                        {payload.placements.map((placement) => <option key={placement} value={placement}>{t(`mobile.placements.${placement}`)}</option>)}
                    </select>
                </label>
                <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                    {t('mobile.title_ar')}
                    <input className={fieldClass} dir="rtl" value={draft.title_ar} maxLength={150} onChange={(e) => set('title_ar', e.target.value)} />
                </label>
                <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                    {t('mobile.title_en')}
                    <input className={fieldClass} dir="ltr" value={draft.title_en} maxLength={150} onChange={(e) => set('title_en', e.target.value)} />
                </label>
                <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                    {t('mobile.subtitle_ar')}
                    <input className={fieldClass} dir="rtl" value={draft.subtitle_ar} maxLength={255} onChange={(e) => set('subtitle_ar', e.target.value)} />
                </label>
                <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                    {t('mobile.subtitle_en')}
                    <input className={fieldClass} dir="ltr" value={draft.subtitle_en} maxLength={255} onChange={(e) => set('subtitle_en', e.target.value)} />
                </label>
                <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                    {t('mobile.action_type')}
                    <select className={fieldClass} value={draft.action_type} onChange={(e) => set('action_type', e.target.value)}>
                        {payload.actions.map((action) => <option key={action} value={action}>{t(`mobile.actions.${action}`)}</option>)}
                    </select>
                </label>
                {draft.action_type !== 'none' && (
                    <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                        {t('mobile.action_value')}
                        <input className={fieldClass} dir="ltr" value={draft.action_value} maxLength={500} onChange={(e) => set('action_value', e.target.value)}
                            placeholder={t(`mobile.action_ph.${draft.action_type}`, { defaultValue: '' })} />
                    </label>
                )}
                <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                    {t('mobile.starts_at')}
                    <input type="datetime-local" className={fieldClass} value={draft.starts_at} onChange={(e) => set('starts_at', e.target.value)} />
                </label>
                <label className="space-y-1 text-xs font-semibold text-[var(--text-secondary)]">
                    {t('mobile.ends_at')}
                    <input type="datetime-local" className={fieldClass} value={draft.ends_at} onChange={(e) => set('ends_at', e.target.value)} />
                </label>
            </div>
            <label className="flex items-center gap-2 text-xs font-semibold text-[var(--text-secondary)]">
                <input type="checkbox" checked={draft.is_active} onChange={(e) => set('is_active', e.target.checked)} />
                {t('mobile.active')}
            </label>
        </div>
    );
};

export const BannersManager: React.FC = () => {
    const { t } = useTranslation('admin');
    const queryClient = useQueryClient();
    const { confirm, ConfirmDialogComponent } = useConfirm();
    const [type, setType] = useState<'slider' | 'banner'>('slider');
    const [draft, setDraft] = useState<Draft | null>(null);
    const [error, setError] = useState<string | null>(null);

    const { data, isLoading } = useQuery({
        queryKey: QUERY_KEY,
        queryFn: async (): Promise<BannersPayload> => (await apiClient.get(`${MOBILE_BASE}/banners`)).data.data,
    });

    const groups = useMemo(() => {
        const list = (data?.banners ?? []).filter((banner) => banner.type === type);
        return (data?.placements ?? []).map((placement) => ({ placement, items: list.filter((banner) => banner.placement === placement) })).filter((group) => group.items.length > 0);
    }, [data, type]);

    const save = useMutation({
        mutationFn: async (current: Draft) => {
            const form = new FormData();
            form.append('type', current.type);
            form.append('placement', current.placement);
            form.append('title[ar]', current.title_ar);
            form.append('title[en]', current.title_en);
            form.append('subtitle[ar]', current.subtitle_ar);
            form.append('subtitle[en]', current.subtitle_en);
            form.append('action_type', current.action_type);
            form.append('action_value', current.action_type === 'none' ? '' : current.action_value);
            form.append('is_active', current.is_active ? '1' : '0');
            form.append('starts_at', current.starts_at);
            form.append('ends_at', current.ends_at);
            if (current.image) form.append('image', current.image);
            if (current.image_en) form.append('image_en', current.image_en);
            if (current.remove_image_en) form.append('remove_image_en', '1');

            const url = current.id ? `${MOBILE_BASE}/banners/${current.id}` : `${MOBILE_BASE}/banners`;
            return (await apiClient.post(url, form)).data.data;
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: QUERY_KEY });
            setDraft(null);
        },
        onError: (e) => setError(errorText(e)),
    });

    const remove = useMutation({
        mutationFn: async (id: number) => apiClient.delete(`${MOBILE_BASE}/banners/${id}`),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: QUERY_KEY }),
    });

    const reorder = useMutation({
        mutationFn: async (ids: number[]) => apiClient.put(`${MOBILE_BASE}/banners/reorder`, { ids }),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: QUERY_KEY }),
    });

    const askDelete = async (banner: MobileBanner) => {
        const ok = await confirm({
            title: t('mobile.delete_banner_title'),
            message: t('mobile.delete_banner_msg'),
            confirmText: t('common.delete'),
            cancelText: t('common.cancel'),
            variant: 'danger',
            icon: Trash2,
        });
        if (ok) remove.mutate(banner.id);
    };

    const submit = () => {
        if (!draft) return;
        if (!draft.id && !draft.image) {
            setError(t('mobile.image_required'));
            return;
        }
        setError(null);
        save.mutate(draft);
    };

    if (isLoading || !data) {
        return <div className="py-20 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</div>;
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="inline-flex rounded-xl bg-[var(--surface-secondary)] p-1 text-xs font-semibold">
                    {(['slider', 'banner'] as const).map((value) => (
                        <button key={value} type="button" onClick={() => setType(value)}
                            className={`rounded-lg px-4 py-1.5 ${type === value ? 'bg-[var(--surface-primary)] text-[var(--text-primary)] shadow-2xs' : 'text-[var(--text-muted)]'}`}>
                            {t(`mobile.types_plural.${value}`)}
                        </button>
                    ))}
                </div>
                <Button onClick={() => { setError(null); setDraft(emptyDraft(type)); }}><Plus className="me-1 h-4 w-4" /> {t(`mobile.add_${type}`)}</Button>
            </div>

            {groups.length === 0 && (
                <Card><p className="py-10 text-center text-xs text-[var(--text-muted)]">{t('mobile.no_banners')}</p></Card>
            )}

            {groups.map((group) => (
                <Card key={group.placement} title={t(`mobile.placements.${group.placement}`)}>
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {group.items.map((banner, index) => {
                            const ctr = banner.views_count > 0 ? Math.round((banner.clicks_count / banner.views_count) * 1000) / 10 : null;
                            return (
                                <div key={banner.id} className="overflow-hidden rounded-xl border border-[var(--border-default)] bg-[var(--surface-primary)]">
                                    <div className="relative aspect-[2/1] bg-[var(--surface-secondary)]">
                                        <img src={banner.image} alt="" className={`h-full w-full object-cover ${banner.is_live ? '' : 'opacity-50 grayscale'}`} />
                                        <span className={`absolute start-2 top-2 rounded-full px-2 py-0.5 text-[10px] font-bold ${banner.is_live ? 'bg-emerald-500 text-white' : 'bg-slate-700 text-white'}`}>
                                            {banner.is_live ? t('mobile.live') : banner.is_active ? t('mobile.scheduled') : t('mobile.inactive')}
                                        </span>
                                    </div>
                                    <div className="space-y-2 p-3">
                                        <p className="truncate text-sm font-bold text-[var(--text-primary)]">{banner.title?.ar || banner.title?.en || `#${banner.id}`}</p>
                                        <p className="truncate text-[11px] text-[var(--text-muted)]">
                                            {t(`mobile.actions.${banner.action_type}`)}{banner.action_value ? `: ${banner.action_value}` : ''}
                                        </p>
                                        <div className="flex items-center gap-3 text-[11px] text-[var(--text-secondary)]">
                                            <span className="inline-flex items-center gap-1"><Eye className="h-3 w-3" />{banner.views_count}</span>
                                            <span className="inline-flex items-center gap-1"><MousePointerClick className="h-3 w-3" />{banner.clicks_count}</span>
                                            {ctr !== null && <span className="font-semibold">CTR {ctr}%</span>}
                                        </div>
                                        <div className="flex items-center justify-between border-t border-[var(--border-default)] pt-2">
                                            <div className="flex gap-1">
                                                <button type="button" disabled={index === 0} className="rounded p-1 hover:bg-[var(--surface-secondary)] disabled:opacity-30"
                                                    onClick={() => reorder.mutate(moveItem(group.items, index, -1).map((item) => item.id))} aria-label={t('mobile.move_up')}>
                                                    <ArrowUp className="h-3.5 w-3.5" />
                                                </button>
                                                <button type="button" disabled={index === group.items.length - 1} className="rounded p-1 hover:bg-[var(--surface-secondary)] disabled:opacity-30"
                                                    onClick={() => reorder.mutate(moveItem(group.items, index, 1).map((item) => item.id))} aria-label={t('mobile.move_down')}>
                                                    <ArrowDown className="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                            <div className="flex gap-1">
                                                <button type="button" className="rounded p-1 text-[var(--text-secondary)] hover:bg-[var(--surface-secondary)]" onClick={() => { setError(null); setDraft(fromBanner(banner)); }} aria-label={t('common.edit')}>
                                                    <Pencil className="h-3.5 w-3.5" />
                                                </button>
                                                <button type="button" className="rounded p-1 text-rose-600 hover:bg-rose-50" onClick={() => askDelete(banner)} aria-label={t('common.delete')}>
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </Card>
            ))}

            <Modal isOpen={draft !== null} onClose={() => setDraft(null)} size="2xl" icon={ImagePlus}
                title={draft?.id ? t('mobile.edit_banner') : t(`mobile.add_${draft?.type ?? 'slider'}`)}
                primaryAction={{ label: t('common.save'), onClick: submit, loading: save.isPending }}
                secondaryAction={{ label: t('common.cancel'), onClick: () => setDraft(null) }}>
                {draft && (
                    <div className="space-y-3">
                        <BannerForm draft={draft} payload={data} onChange={setDraft} />
                        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
                    </div>
                )}
            </Modal>
            {ConfirmDialogComponent}
        </div>
    );
};
