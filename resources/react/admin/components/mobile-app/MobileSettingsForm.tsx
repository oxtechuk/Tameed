import React, { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { ArrowDown, ArrowUp, Save } from 'lucide-react';
import { apiClient } from '../../api/client';
import { Card } from '../../../shared/components/ui/Card';
import { Button } from '../../../shared/components/ui/Button';
import { MOBILE_BASE, errorText, fieldClass, moveItem, type Dict } from './shared';

export const MOBILE_SETTINGS_KEY = ['admin', 'mobile-app', 'settings'];

export interface MobileSettingsPayload {
    settings: Dict;
    otp_channels: string[];
    home_blocks: string[];
    sections: string[];
    integration: { mobile_api: string; store_api: string };
}

export const useMobileSettings = () =>
    useQuery({
        queryKey: MOBILE_SETTINGS_KEY,
        queryFn: async (): Promise<MobileSettingsPayload> => (await apiClient.get(`${MOBILE_BASE}/settings`)).data.data,
    });

const label = 'space-y-1 text-xs font-semibold text-[var(--text-secondary)]';

export const MobileSettingsForm: React.FC = () => {
    const { t } = useTranslation('admin');
    const queryClient = useQueryClient();
    const { data } = useMobileSettings();
    const [draft, setDraft] = useState<Dict | null>(null);
    const [notice, setNotice] = useState<{ ok: boolean; text: string } | null>(null);

    useEffect(() => {
        if (data && !draft) setDraft(structuredClone(data.settings));
    }, [data, draft]);

    const save = useMutation({
        mutationFn: async () => (await apiClient.put(`${MOBILE_BASE}/settings`, { settings: draft })).data.data as MobileSettingsPayload,
        onSuccess: (payload) => {
            queryClient.setQueryData(MOBILE_SETTINGS_KEY, payload);
            setDraft(structuredClone(payload.settings));
            setNotice({ ok: true, text: t('mobile.saved') });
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

    const enabledBlocks: string[] = draft.home?.blocks ?? [];
    const allBlocks = [...enabledBlocks, ...data.home_blocks.filter((block) => !enabledBlocks.includes(block))];

    return (
        <div className="space-y-5">
            <Card title={t('mobile.s_general')}>
                <div className="grid gap-4 md:grid-cols-3">
                    <label className={label}>
                        {t('mobile.s_app_name_ar')}
                        <input className={fieldClass} dir="rtl" value={draft.app_name?.ar ?? ''} onChange={(e) => set('app_name.ar', e.target.value)} />
                    </label>
                    <label className={label}>
                        {t('mobile.s_app_name_en')}
                        <input className={fieldClass} dir="ltr" value={draft.app_name?.en ?? ''} onChange={(e) => set('app_name.en', e.target.value)} />
                    </label>
                    <label className={label}>
                        {t('mobile.s_color')}
                        <div className="flex gap-2">
                            <input type="color" value={draft.primary_color} onChange={(e) => set('primary_color', e.target.value)} className="h-9 w-12 rounded border border-[var(--border-default)]" />
                            <input className={fieldClass} dir="ltr" value={draft.primary_color} onChange={(e) => set('primary_color', e.target.value)} />
                        </div>
                    </label>
                </div>
            </Card>

            <Card title={t('mobile.s_versions')} subtitle={t('mobile.s_versions_hint')}>
                <div className="grid gap-4 md:grid-cols-2">
                    {(['ios', 'android'] as const).map((os) => (
                        <div key={os} className="space-y-3 rounded-xl border border-[var(--border-default)] p-3">
                            <p className="text-sm font-bold text-[var(--text-primary)]">{t(`mobile.platforms.${os}`)}</p>
                            <div className="grid grid-cols-2 gap-3">
                                <label className={label}>
                                    {t('mobile.s_min_version')}
                                    <input className={fieldClass} dir="ltr" value={draft.versions?.[os]?.min_version ?? ''} onChange={(e) => set(`versions.${os}.min_version`, e.target.value)} />
                                </label>
                                <label className={label}>
                                    {t('mobile.s_latest_version')}
                                    <input className={fieldClass} dir="ltr" value={draft.versions?.[os]?.latest_version ?? ''} onChange={(e) => set(`versions.${os}.latest_version`, e.target.value)} />
                                </label>
                            </div>
                            <label className={label}>
                                {t('mobile.s_store_url')}
                                <input className={fieldClass} dir="ltr" value={draft.versions?.[os]?.store_url ?? ''} onChange={(e) => set(`versions.${os}.store_url`, e.target.value)}
                                    placeholder={os === 'ios' ? 'https://apps.apple.com/app/id...' : 'https://play.google.com/store/apps/details?id=...'} />
                            </label>
                        </div>
                    ))}
                </div>
            </Card>

            <Card title={t('mobile.s_maintenance')}>
                <div className="space-y-3">
                    <label className="flex items-center gap-2 text-xs font-semibold text-[var(--text-secondary)]">
                        <input type="checkbox" checked={!!draft.maintenance?.enabled} onChange={(e) => set('maintenance.enabled', e.target.checked)} />
                        {t('mobile.s_maintenance_enabled')}
                    </label>
                    <div className="grid gap-3 md:grid-cols-2">
                        <label className={label}>
                            {t('mobile.s_message_ar')}
                            <textarea rows={2} className={fieldClass} dir="rtl" value={draft.maintenance?.message?.ar ?? ''} onChange={(e) => set('maintenance.message.ar', e.target.value)} />
                        </label>
                        <label className={label}>
                            {t('mobile.s_message_en')}
                            <textarea rows={2} className={fieldClass} dir="ltr" value={draft.maintenance?.message?.en ?? ''} onChange={(e) => set('maintenance.message.en', e.target.value)} />
                        </label>
                    </div>
                </div>
            </Card>

            <Card title={t('mobile.s_auth')}>
                <div className="grid gap-4 md:grid-cols-2">
                    <div className="space-y-3">
                        <label className="flex items-center gap-2 text-xs font-semibold text-[var(--text-secondary)]">
                            <input type="checkbox" checked={!!draft.auth?.guest_browsing} onChange={(e) => set('auth.guest_browsing', e.target.checked)} />
                            {t('mobile.s_guest_browsing')}
                        </label>
                        <label className={label}>
                            {t('mobile.s_otp_channel')}
                            <select className={fieldClass} value={draft.auth?.otp_channel} onChange={(e) => set('auth.otp_channel', e.target.value)}>
                                {data.otp_channels.map((channel) => <option key={channel} value={channel}>{t(`mobile.otp_channels.${channel}`)}</option>)}
                            </select>
                        </label>
                        <label className={label}>
                            {t('mobile.s_otp_length')}
                            <select className={fieldClass} value={draft.auth?.otp_length} onChange={(e) => set('auth.otp_length', Number(e.target.value))}>
                                {[4, 5, 6].map((length) => <option key={length} value={length}>{length}</option>)}
                            </select>
                        </label>
                    </div>
                    <div className="space-y-3 rounded-xl bg-[var(--surface-secondary)] p-3">
                        <p className="text-xs font-bold text-[var(--text-primary)]">{t('mobile.s_review')}</p>
                        <p className="text-[11px] text-[var(--text-muted)]">{t('mobile.s_review_hint')}</p>
                        <div className="grid grid-cols-2 gap-3">
                            <label className={label}>
                                {t('mobile.s_review_phone')}
                                <input className={fieldClass} dir="ltr" value={draft.auth?.review_phone ?? ''} placeholder="05xxxxxxxx" onChange={(e) => set('auth.review_phone', e.target.value)} />
                            </label>
                            <label className={label}>
                                {t('mobile.s_review_code')}
                                <input className={fieldClass} dir="ltr" value={draft.auth?.review_code ?? ''} placeholder="1234" onChange={(e) => set('auth.review_code', e.target.value)} />
                            </label>
                        </div>
                    </div>
                </div>
            </Card>

            <Card title={t('mobile.s_contact')} subtitle={t('mobile.s_contact_hint')}>
                <div className="grid gap-4 md:grid-cols-3">
                    {(['phone', 'whatsapp', 'email'] as const).map((key) => (
                        <label key={key} className={label}>
                            {t(`mobile.s_contact_${key}`)}
                            <input className={fieldClass} dir="ltr" value={draft.contact?.[key] ?? ''} onChange={(e) => set(`contact.${key}`, e.target.value)} />
                        </label>
                    ))}
                </div>
            </Card>

            <Card title={t('mobile.s_home')} subtitle={t('mobile.s_home_hint')}>
                <div className="grid gap-5 lg:grid-cols-2">
                    <div className="space-y-2">
                        {allBlocks.map((block) => {
                            const index = enabledBlocks.indexOf(block);
                            const enabled = index !== -1;
                            return (
                                <div key={block} className={`flex items-center gap-2 rounded-xl border px-3 py-2 ${enabled ? 'border-[var(--border-default)] bg-[var(--surface-primary)]' : 'border-dashed border-[var(--border-default)] opacity-60'}`}>
                                    <input type="checkbox" checked={enabled}
                                        onChange={(e) => set('home.blocks', e.target.checked ? [...enabledBlocks, block] : enabledBlocks.filter((item) => item !== block))} />
                                    <span className="flex-1 text-xs font-semibold text-[var(--text-primary)]">{t(`mobile.blocks.${block}`)}</span>
                                    {enabled && (
                                        <>
                                            <button type="button" disabled={index === 0} className="rounded p-1 hover:bg-[var(--surface-secondary)] disabled:opacity-30" onClick={() => set('home.blocks', moveItem(enabledBlocks, index, -1))} aria-label={t('mobile.move_up')}><ArrowUp className="h-3.5 w-3.5" /></button>
                                            <button type="button" disabled={index === enabledBlocks.length - 1} className="rounded p-1 hover:bg-[var(--surface-secondary)] disabled:opacity-30" onClick={() => set('home.blocks', moveItem(enabledBlocks, index, 1))} aria-label={t('mobile.move_down')}><ArrowDown className="h-3.5 w-3.5" /></button>
                                        </>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                    <div className="space-y-3">
                        {data.sections.map((section) => (
                            <div key={section} className="grid grid-cols-2 gap-2">
                                <label className={label}>
                                    {t(`mobile.sections.${section}`)} (AR)
                                    <input className={fieldClass} dir="rtl" value={draft.home?.section_titles?.[section]?.ar ?? ''} onChange={(e) => set(`home.section_titles.${section}.ar`, e.target.value)} />
                                </label>
                                <label className={label}>
                                    {t(`mobile.sections.${section}`)} (EN)
                                    <input className={fieldClass} dir="ltr" value={draft.home?.section_titles?.[section]?.en ?? ''} onChange={(e) => set(`home.section_titles.${section}.en`, e.target.value)} />
                                </label>
                            </div>
                        ))}
                    </div>
                </div>
            </Card>

            <Card title={t('mobile.s_data')}>
                <label className={`${label} block max-w-xs`}>
                    {t('mobile.s_retention')}
                    <input type="number" min={30} max={1825} className={fieldClass} value={draft.retention_days} onChange={(e) => set('retention_days', Number(e.target.value))} />
                    <span className="block font-normal text-[var(--text-muted)]">{t('mobile.s_retention_hint')}</span>
                </label>
            </Card>

            <div className="flex items-center justify-end gap-3">
                {notice && <span className={`text-xs font-semibold ${notice.ok ? 'text-emerald-700' : 'text-rose-700'}`}>{notice.text}</span>}
                <Button onClick={() => save.mutate()} loading={save.isPending}><Save className="me-1 h-4 w-4" /> {t('mobile.save')}</Button>
            </div>
        </div>
    );
};
