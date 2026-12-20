import { useTranslation } from 'react-i18next';

export const MOBILE_BASE = '/modules/mobile-app';

export type Dict = Record<string, any>;
export type Localized = { ar: string | null; en: string | null };

export interface MobileBanner {
    id: number;
    type: 'slider' | 'banner';
    placement: string;
    title: Localized;
    subtitle: Localized;
    image: string;
    image_en: string | null;
    action_type: string;
    action_value: string | null;
    sort_order: number;
    is_active: boolean;
    is_live: boolean;
    starts_at: string | null;
    ends_at: string | null;
    views_count: number;
    clicks_count: number;
}

export interface BannersPayload {
    banners: MobileBanner[];
    types: string[];
    placements: string[];
    actions: string[];
}

export interface PickerCar {
    id: number;
    name: string;
    brand: string | null;
    year: number | string | null;
    image: string | null;
    price: number | null;
    is_active: boolean;
}

export const fieldClass =
    'w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] px-3 py-2 text-sm text-[var(--text-primary)] focus:outline-hidden focus:border-[var(--tenant-primary)]';

export const errorText = (e: unknown): string => {
    const data = (e as any)?.response?.data;
    const firstError = data?.errors ? Object.values(data.errors as Record<string, string[]>)[0]?.[0] : null;
    return firstError || data?.message || (e as Error)?.message || 'Error';
};

/** "2026-12-16T10:00:00+03:00" → "<input type=datetime-local>" value. */
export const toLocalInput = (iso: string | null): string => {
    if (!iso) return '';
    const date = new Date(iso);
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
};

export const useMobileDate = () => {
    const { i18n } = useTranslation('admin');
    const locale = i18n.language === 'en' ? 'en-US' : 'ar-EG';
    return (value: string | null, withTime = true): string =>
        value ? new Date(value).toLocaleString(locale, withTime ? { dateStyle: 'medium', timeStyle: 'short' } : { dateStyle: 'medium' }) : '—';
};

export const moveItem = <T,>(list: T[], index: number, delta: number): T[] => {
    const target = index + delta;
    if (target < 0 || target >= list.length) return list;
    const next = [...list];
    [next[index], next[target]] = [next[target], next[index]];
    return next;
};
