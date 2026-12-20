import React, { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { ArrowDown, ArrowUp, Car, Plus, Save, Search, X } from 'lucide-react';
import { apiClient } from '../../api/client';
import { Card } from '../../../shared/components/ui/Card';
import { Button } from '../../../shared/components/ui/Button';
import { useDebouncedValue } from '../../../shared/hooks/useDebouncedValue';
import { MOBILE_BASE, errorText, moveItem, type PickerCar } from './shared';

const QUERY_KEY = ['admin', 'mobile-app', 'featured'];
const NO_CARS: PickerCar[] = [];

interface FeaturedPayload {
    sections: Record<string, PickerCar[]>;
    section_keys: string[];
}

const CarRow: React.FC<{ car: PickerCar; children?: React.ReactNode }> = ({ car, children }) => (
    <div className="flex items-center gap-3 rounded-xl border border-[var(--border-default)] bg-[var(--surface-primary)] p-2">
        <div className="h-10 w-14 shrink-0 overflow-hidden rounded-lg bg-[var(--surface-secondary)]">
            {car.image ? <img src={car.image} alt="" className="h-full w-full object-cover" /> : <Car className="m-auto mt-2.5 h-5 w-5 text-[var(--text-muted)]" />}
        </div>
        <div className="min-w-0 flex-1">
            <p className={`truncate text-xs font-bold ${car.is_active ? 'text-[var(--text-primary)]' : 'text-[var(--text-muted)] line-through'}`}>{car.name}</p>
            <p className="truncate text-[11px] text-[var(--text-muted)]">{[car.brand, car.year].filter(Boolean).join(' · ')}</p>
        </div>
        {children}
    </div>
);

const SectionEditor: React.FC<{ section: string; cars: PickerCar[] }> = ({ section, cars }) => {
    const { t } = useTranslation('admin');
    const queryClient = useQueryClient();
    const [list, setList] = useState<PickerCar[]>(cars);
    const [search, setSearch] = useState('');
    const [notice, setNotice] = useState<{ ok: boolean; text: string } | null>(null);
    const debouncedSearch = useDebouncedValue(search, 300);
    const dirty = list.map((car) => car.id).join(',') !== cars.map((car) => car.id).join(',');

    useEffect(() => setList(cars), [cars]);

    const { data: results = [], isFetching } = useQuery({
        queryKey: ['admin', 'mobile-app', 'car-picker', debouncedSearch],
        queryFn: async (): Promise<PickerCar[]> => (await apiClient.get(`${MOBILE_BASE}/cars`, { params: { search: debouncedSearch || undefined } })).data.data,
        enabled: debouncedSearch.length > 0,
    });

    const save = useMutation({
        mutationFn: async () => (await apiClient.put(`${MOBILE_BASE}/featured/${section}`, { car_ids: list.map((car) => car.id) })).data.data as FeaturedPayload,
        onSuccess: (payload) => {
            queryClient.setQueryData(QUERY_KEY, payload);
            setNotice({ ok: true, text: t('mobile.saved') });
        },
        onError: (e) => setNotice({ ok: false, text: errorText(e) }),
    });

    const add = (car: PickerCar) => {
        if (!list.some((item) => item.id === car.id)) setList([...list, car]);
        setNotice(null);
    };

    return (
        <Card title={t(`mobile.sections.${section}`)} subtitle={t('mobile.section_hint')}
            action={<Button size="sm" onClick={() => save.mutate()} loading={save.isPending} disabled={!dirty}><Save className="me-1 h-3.5 w-3.5" /> {t('mobile.save')}</Button>}>
            <div className="grid gap-4 lg:grid-cols-2">
                <div className="space-y-2">
                    {list.length === 0 && <p className="rounded-xl border border-dashed border-[var(--border-default)] py-8 text-center text-xs text-[var(--text-muted)]">{t('mobile.no_featured')}</p>}
                    {list.map((car, index) => (
                        <CarRow key={car.id} car={car}>
                            <span className="text-[11px] font-bold text-[var(--text-muted)]">{index + 1}</span>
                            <button type="button" disabled={index === 0} className="rounded p-1 hover:bg-[var(--surface-secondary)] disabled:opacity-30" onClick={() => setList(moveItem(list, index, -1))} aria-label={t('mobile.move_up')}><ArrowUp className="h-3.5 w-3.5" /></button>
                            <button type="button" disabled={index === list.length - 1} className="rounded p-1 hover:bg-[var(--surface-secondary)] disabled:opacity-30" onClick={() => setList(moveItem(list, index, 1))} aria-label={t('mobile.move_down')}><ArrowDown className="h-3.5 w-3.5" /></button>
                            <button type="button" className="rounded p-1 text-rose-600 hover:bg-rose-50" onClick={() => setList(list.filter((item) => item.id !== car.id))} aria-label={t('common.delete')}><X className="h-3.5 w-3.5" /></button>
                        </CarRow>
                    ))}
                    {notice && <p className={`text-xs font-semibold ${notice.ok ? 'text-emerald-700' : 'text-rose-700'}`}>{notice.text}</p>}
                </div>
                <div className="space-y-2">
                    <div className="relative">
                        <Search className="absolute start-3 top-2.5 h-4 w-4 text-[var(--text-muted)]" />
                        <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('mobile.search_cars_ph')}
                            className="w-full rounded-[var(--radius-md)] border border-[var(--border-default)] bg-[var(--surface-primary)] py-1.5 ps-9 pe-3 text-xs focus:border-[var(--tenant-primary)] focus:outline-hidden" />
                    </div>
                    {isFetching && <p className="text-[11px] text-[var(--text-muted)]">{t('common.loading')}</p>}
                    <div className="max-h-80 space-y-2 overflow-y-auto">
                        {results.map((car) => {
                            const added = list.some((item) => item.id === car.id);
                            return (
                                <CarRow key={car.id} car={car}>
                                    <button type="button" disabled={added} onClick={() => add(car)}
                                        className="inline-flex items-center gap-1 rounded-full border border-[var(--border-default)] px-2.5 py-1 text-[11px] font-semibold hover:bg-[var(--surface-secondary)] disabled:opacity-40">
                                        <Plus className="h-3 w-3" /> {added ? t('mobile.added') : t('mobile.add')}
                                    </button>
                                </CarRow>
                            );
                        })}
                    </div>
                </div>
            </div>
        </Card>
    );
};

export const FeaturedManager: React.FC = () => {
    const { t } = useTranslation('admin');

    const { data, isLoading } = useQuery({
        queryKey: QUERY_KEY,
        queryFn: async (): Promise<FeaturedPayload> => (await apiClient.get(`${MOBILE_BASE}/featured`)).data.data,
    });

    if (isLoading || !data) {
        return <div className="py-20 text-center text-xs text-[var(--text-muted)]">{t('common.loading')}</div>;
    }

    return (
        <div className="space-y-5">
            {data.section_keys.map((section) => <SectionEditor key={section} section={section} cars={data.sections[section] ?? NO_CARS} />)}
        </div>
    );
};
