import React, { useEffect, useState } from 'react';
import { useQuery, useMutation, useQueryClient, keepPreviousData } from '@tanstack/react-query';
import { Building2, Car as CarIcon, Edit3, Link2, Phone, Plus, Search, Trash2, X } from 'lucide-react';
import { apiClient } from '../api/client';
import { Card } from '../components/ui/Card';
import { Button } from '../components/ui/Button';
import { Badge } from '../components/ui/Badge';
import { Input } from '../components/ui/Input';
import type { ApiResponse } from '../types/auth';

interface Agency {
    id: number;
    name: string;
    phone?: string | null;
    notes?: string | null;
    cars_count: number;
    cars_quantity: number;
}

interface AgencyCar {
    id: number;
    name: string;
    model: string;
    year: number;
    thumbnail?: string | null;
    brand?: string | null;
    total_quantity: number;
    agencies: { id: number; name: string; quantity: number }[];
}

interface LinkDraft {
    agencyId?: number;
    car?: AgencyCar;
    quantity?: number;
}

const QUERY_KEY = ['admin', 'agencies'];
const fieldClass =
    'w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:outline-hidden focus:border-indigo-600';

const errorMessage = (error: any): string => {
    const errors = error?.response?.data?.errors;
    const first = errors ? (Object.values(errors)[0] as string[])?.[0] : null;
    return first || 'حدث خطأ، حاول مرة أخرى';
};

const useDebounced = (value: string): string => {
    const [debounced, setDebounced] = useState(value);
    useEffect(() => {
        const timeout = setTimeout(() => setDebounced(value), 300);
        return () => clearTimeout(timeout);
    }, [value]);
    return debounced;
};

const Modal: React.FC<{ title: string; onClose: () => void; children: React.ReactNode }> = ({ title, onClose, children }) => (
    <div className="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4">
        <div role="dialog" aria-modal="true" aria-label={title} className="bg-white rounded-2xl max-w-md w-full max-h-full overflow-y-auto p-6 shadow-xl border border-slate-200">
            <div className="flex items-center justify-between mb-4">
                <h2 className="text-base font-bold text-slate-900">{title}</h2>
                <button type="button" onClick={onClose} aria-label="إغلاق" className="p-1 rounded-md text-slate-400 hover:bg-slate-100">
                    <X className="h-4 w-4" />
                </button>
            </div>
            {children}
        </div>
    </div>
);

const Spinner: React.FC = () => (
    <div className="flex justify-center py-16">
        <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-indigo-600"></div>
    </div>
);

const AgencyModal: React.FC<{ agency?: Agency; onClose: () => void }> = ({ agency, onClose }) => {
    const queryClient = useQueryClient();
    const [form, setForm] = useState({ name: agency?.name ?? '', phone: agency?.phone ?? '', notes: agency?.notes ?? '' });

    const save = useMutation({
        mutationFn: () => (agency ? apiClient.put(`/agencies/${agency.id}`, form) : apiClient.post('/agencies', form)),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: QUERY_KEY });
            onClose();
        },
    });

    return (
        <Modal title={agency ? 'تعديل التوكيل / الشركة' : 'إضافة توكيل / شركة'} onClose={onClose}>
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    save.mutate();
                }}
            >
                <Input label="اسم التوكيل أو الشركة" name="name" required maxLength={150} autoFocus value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
                <Input label="رقم الهاتف (اختياري)" name="phone" maxLength={30} value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} />
                <Input label="ملاحظات (اختياري)" name="notes" maxLength={1000} value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
                {save.isError && <p className="text-xs text-rose-600 font-medium">{errorMessage(save.error)}</p>}
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" loading={save.isPending}>حفظ</Button>
                </div>
            </form>
        </Modal>
    );
};

const LinkModal: React.FC<{ agencies: Agency[]; draft: LinkDraft; onClose: () => void }> = ({ agencies, draft, onClose }) => {
    const queryClient = useQueryClient();
    const [agencyId, setAgencyId] = useState(draft.agencyId ? String(draft.agencyId) : '');
    const [car, setCar] = useState<AgencyCar | undefined>(draft.car);
    const [quantity, setQuantity] = useState(String(draft.quantity ?? 1));
    const [carSearch, setCarSearch] = useState('');
    const debouncedSearch = useDebounced(carSearch);

    const { data: options = [], isFetching } = useQuery({
        queryKey: [...QUERY_KEY, 'car-options', debouncedSearch],
        enabled: !car,
        queryFn: async () => {
            const res = await apiClient.get<ApiResponse<AgencyCar[]>>('/agency-cars', {
                params: { per_page: 20, search: debouncedSearch || undefined },
            });
            return res.data.data;
        },
    });

    const current = car?.agencies.find((a) => String(a.id) === agencyId);

    const save = useMutation({
        mutationFn: () => apiClient.put(`/agencies/${agencyId}/cars/${car!.id}`, { quantity: Number(quantity) }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: QUERY_KEY });
            onClose();
        },
    });

    return (
        <Modal title="ربط سيارة بتوكيل / شركة" onClose={onClose}>
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    save.mutate();
                }}
            >
                <div>
                    <label htmlFor="link-car-search" className="block text-xs font-semibold text-slate-700 mb-1.5">السيارة</label>
                    {car ? (
                        <div className="flex items-center justify-between gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <span>{car.name} ({car.year})</span>
                            <button type="button" onClick={() => setCar(undefined)} className="text-xs font-semibold text-indigo-600">تغيير</button>
                        </div>
                    ) : (
                        <>
                            <input id="link-car-search" className={fieldClass} placeholder="ابحث باسم السيارة أو الموديل..." value={carSearch} onChange={(e) => setCarSearch(e.target.value)} />
                            <div className="mt-2 max-h-48 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
                                {options.map((option) => (
                                    <button key={option.id} type="button" onClick={() => setCar(option)} className="block w-full px-3 py-2 text-start text-sm hover:bg-indigo-50">
                                        {option.name} <span className="text-xs text-slate-500">{option.brand} - {option.year}</span>
                                    </button>
                                ))}
                                {options.length === 0 && (
                                    <p className="px-3 py-4 text-center text-xs text-slate-400">{isFetching ? 'جاري البحث...' : 'لا توجد سيارات مطابقة'}</p>
                                )}
                            </div>
                        </>
                    )}
                </div>
                <div>
                    <label htmlFor="link-agency" className="block text-xs font-semibold text-slate-700 mb-1.5">التوكيل / الشركة</label>
                    <select id="link-agency" required className={fieldClass} value={agencyId} onChange={(e) => setAgencyId(e.target.value)}>
                        <option value="">اختر التوكيل</option>
                        {agencies.map((agency) => (
                            <option key={agency.id} value={agency.id}>{agency.name}</option>
                        ))}
                    </select>
                </div>
                <Input
                    label="العدد"
                    name="quantity"
                    type="number"
                    min={1}
                    max={100000}
                    required
                    value={quantity}
                    onChange={(e) => setQuantity(e.target.value)}
                    helper={current ? `العدد المسجل حالياً ${current.quantity}، وسيتم استبداله بالعدد الجديد` : undefined}
                />
                {save.isError && <p className="text-xs text-rose-600 font-medium">{errorMessage(save.error)}</p>}
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="outline" onClick={onClose}>إلغاء</Button>
                    <Button type="submit" disabled={!car} loading={save.isPending}>حفظ</Button>
                </div>
            </form>
        </Modal>
    );
};

export const AgenciesPage: React.FC = () => {
    const queryClient = useQueryClient();
    const [tab, setTab] = useState<'agencies' | 'cars'>('agencies');
    const [search, setSearch] = useState('');
    const [filter, setFilter] = useState('');
    const [page, setPage] = useState(1);
    const [agencyModal, setAgencyModal] = useState<{ agency?: Agency } | null>(null);
    const [linkDraft, setLinkDraft] = useState<LinkDraft | null>(null);
    const debouncedSearch = useDebounced(search);

    const agenciesQuery = useQuery({
        queryKey: [...QUERY_KEY, 'list'],
        queryFn: async () => (await apiClient.get<ApiResponse<Agency[]>>('/agencies', { params: { all: 1 } })).data.data,
    });

    const carsQuery = useQuery({
        queryKey: [...QUERY_KEY, 'cars', { search: debouncedSearch, filter, page }],
        enabled: tab === 'cars',
        placeholderData: keepPreviousData,
        queryFn: async () => {
            const params: Record<string, string | number> = { page, per_page: 20 };
            if (debouncedSearch) params.search = debouncedSearch;
            if (filter === 'assigned') params.assigned = 1;
            else if (filter === 'unassigned') params.assigned = 0;
            else if (filter) params.agency_id = filter;
            return (await apiClient.get<ApiResponse<AgencyCar[]>>('/agency-cars', { params })).data;
        },
    });

    const refresh = () => queryClient.invalidateQueries({ queryKey: QUERY_KEY });
    const onError = (error: unknown) => window.alert(errorMessage(error));

    const deleteAgency = useMutation({
        mutationFn: (id: number) => apiClient.delete(`/agencies/${id}`),
        onSuccess: (_, id) => {
            if (filter === String(id)) setFilter('');
            refresh();
        },
        onError,
    });

    const unlink = useMutation({
        mutationFn: ({ agencyId, carId }: { agencyId: number; carId: number }) => apiClient.delete(`/agencies/${agencyId}/cars/${carId}`),
        onSuccess: refresh,
        onError,
    });

    const agencies = agenciesQuery.data ?? [];
    const visibleAgencies = agencies.filter((a) => a.name.toLowerCase().includes(search.trim().toLowerCase()));
    const cars = carsQuery.data?.data ?? [];
    const meta = carsQuery.data?.meta;
    const totalQuantity = agencies.reduce((sum, a) => sum + a.cars_quantity, 0);

    const switchTab = (next: 'agencies' | 'cars', nextFilter = '') => {
        setTab(next);
        setFilter(nextFilter);
        setSearch('');
        setPage(1);
    };

    if (agenciesQuery.isError) {
        const status = (agenciesQuery.error as any)?.response?.status;
        return (
            <Card>
                <p className="text-center py-12 text-sm text-slate-500">
                    {status === 404
                        ? 'موديول التوكيلات غير مفعّل. يمكن تفعيله من نظام الموديولات.'
                        : status === 403
                          ? 'ليس لديك صلاحية لعرض التوكيلات.'
                          : 'تعذر تحميل التوكيلات، حاول مرة أخرى.'}
                </p>
            </Card>
        );
    }

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">التوكيلات والشركات</h1>
                    <p className="text-xs text-slate-500 mt-1">
                        {agencies.length} توكيل / شركة، وإجمالي السيارات لديهم {totalQuantity.toLocaleString()}
                    </p>
                </div>
                <div className="flex gap-2">
                    <Button variant="outline" disabled={agencies.length === 0} onClick={() => setLinkDraft({})}>
                        <Link2 className="h-4 w-4 me-1.5" /> ربط سيارة
                    </Button>
                    <Button onClick={() => setAgencyModal({})}>
                        <Plus className="h-4 w-4 me-1.5" /> إضافة توكيل
                    </Button>
                </div>
            </div>

            <div className="bg-white rounded-xl border border-slate-200/80 p-4 shadow-xs flex flex-col sm:flex-row gap-3 sm:items-center justify-between">
                <div className="flex gap-1.5">
                    {([['agencies', 'التوكيلات'], ['cars', 'السيارة عند مين']] as const).map(([value, label]) => (
                        <button
                            key={value}
                            type="button"
                            aria-pressed={tab === value}
                            onClick={() => switchTab(value)}
                            className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors ${
                                tab === value ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
                            }`}
                        >
                            {label}
                        </button>
                    ))}
                </div>
                <div className="flex flex-col sm:flex-row gap-2">
                    {tab === 'cars' && (
                        <select
                            aria-label="تصفية حسب التوكيل"
                            value={filter}
                            onChange={(e) => {
                                setFilter(e.target.value);
                                setPage(1);
                            }}
                            className="px-3 py-1.5 text-xs rounded-lg border border-slate-300 bg-white focus:outline-hidden focus:border-indigo-600"
                        >
                            <option value="">كل السيارات</option>
                            <option value="assigned">مرتبطة بتوكيل</option>
                            <option value="unassigned">غير مرتبطة</option>
                            {agencies.map((a) => (
                                <option key={a.id} value={a.id}>{a.name}</option>
                            ))}
                        </select>
                    )}
                    <div className="relative sm:w-64">
                        <Search className="absolute start-3 top-2 h-4 w-4 text-slate-400" />
                        <input
                            type="text"
                            aria-label="بحث"
                            placeholder={tab === 'agencies' ? 'بحث باسم التوكيل...' : 'بحث باسم السيارة أو الموديل...'}
                            value={search}
                            onChange={(e) => {
                                setSearch(e.target.value);
                                setPage(1);
                            }}
                            className="w-full ps-9 pe-3 py-1.5 text-xs rounded-lg border border-slate-300 focus:outline-hidden focus:border-indigo-600"
                        />
                    </div>
                </div>
            </div>

            {tab === 'agencies' &&
                (agenciesQuery.isLoading ? (
                    <Spinner />
                ) : visibleAgencies.length === 0 ? (
                    <Card>
                        <div className="text-center py-12 text-slate-400 text-xs">
                            <Building2 className="h-10 w-10 mx-auto mb-2 opacity-50" />
                            {agencies.length === 0 ? 'لا توجد توكيلات بعد. ابدأ بإضافة أول توكيل أو شركة.' : 'لا توجد نتائج مطابقة.'}
                        </div>
                    </Card>
                ) : (
                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                        {visibleAgencies.map((agency) => (
                            <Card key={agency.id}>
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <h3 className="font-bold text-sm text-slate-800 break-words">{agency.name}</h3>
                                        {agency.phone && (
                                            <p className="text-xs text-slate-500 mt-1 flex items-center gap-1">
                                                <Phone className="h-3 w-3" /> <span dir="ltr">{agency.phone}</span>
                                            </p>
                                        )}
                                    </div>
                                    <div className="flex gap-1 shrink-0">
                                        <button type="button" title="تعديل" onClick={() => setAgencyModal({ agency })} className="p-1 rounded-md text-slate-400 hover:text-indigo-600 hover:bg-slate-100">
                                            <Edit3 className="h-4 w-4" />
                                        </button>
                                        <button
                                            type="button"
                                            title="حذف"
                                            onClick={() => {
                                                if (window.confirm(`حذف "${agency.name}" وكل ارتباطات السيارات به؟`)) deleteAgency.mutate(agency.id);
                                            }}
                                            className="p-1 rounded-md text-slate-400 hover:text-rose-600 hover:bg-slate-100"
                                        >
                                            <Trash2 className="h-4 w-4" />
                                        </button>
                                    </div>
                                </div>
                                {agency.notes && <p className="text-xs text-slate-500 mt-2 line-clamp-2">{agency.notes}</p>}
                                <p className="mt-4 text-2xl font-bold text-slate-900">
                                    {agency.cars_quantity.toLocaleString()} <span className="text-xs font-medium text-slate-500">سيارة ({agency.cars_count} موديل)</span>
                                </p>
                                <div className="mt-4 pt-3 border-t border-slate-100 flex gap-2">
                                    <Button size="sm" variant="outline" onClick={() => switchTab('cars', String(agency.id))}>عرض السيارات</Button>
                                    <Button size="sm" variant="ghost" onClick={() => setLinkDraft({ agencyId: agency.id })}>
                                        <Link2 className="h-3.5 w-3.5 me-1" /> ربط سيارة
                                    </Button>
                                </div>
                            </Card>
                        ))}
                    </div>
                ))}

            {tab === 'cars' &&
                (carsQuery.isLoading ? (
                    <Spinner />
                ) : carsQuery.isError ? (
                    <Card><p className="text-center py-12 text-xs text-rose-600">تعذر تحميل السيارات، حاول مرة أخرى.</p></Card>
                ) : cars.length === 0 ? (
                    <Card>
                        <div className="text-center py-12 text-slate-400 text-xs">
                            <CarIcon className="h-10 w-10 mx-auto mb-2 opacity-50" />
                            لا توجد سيارات مطابقة.
                        </div>
                    </Card>
                ) : (
                    <div className="bg-white rounded-xl border border-slate-200/80 shadow-xs overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-slate-50 text-xs text-slate-500">
                                <tr>
                                    <th className="px-4 py-3 text-start font-semibold">السيارة</th>
                                    <th className="px-4 py-3 text-start font-semibold">العدد الكلي</th>
                                    <th className="px-4 py-3 text-start font-semibold">عند مين</th>
                                    <th className="px-4 py-3"><span className="sr-only">إجراءات</span></th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {cars.map((car) => (
                                    <tr key={car.id}>
                                        <td className="px-4 py-3">
                                            <p className="font-semibold text-slate-900">{car.name}</p>
                                            <p className="text-xs text-slate-500">{[car.brand, car.year].filter(Boolean).join(' - ')}</p>
                                        </td>
                                        <td className="px-4 py-3 font-bold text-slate-900">{car.total_quantity.toLocaleString()}</td>
                                        <td className="px-4 py-3">
                                            <div className="flex flex-wrap gap-1.5">
                                                {car.agencies.length === 0 && <Badge>غير مرتبطة</Badge>}
                                                {car.agencies.map((agency) => (
                                                    <Badge key={agency.id} variant="primary" className="gap-1.5">
                                                        <button type="button" title="تعديل العدد" onClick={() => setLinkDraft({ agencyId: agency.id, car, quantity: agency.quantity })}>
                                                            {agency.name}: {agency.quantity.toLocaleString()}
                                                        </button>
                                                        <button
                                                            type="button"
                                                            title="إلغاء الربط"
                                                            aria-label={`إلغاء ربط ${car.name} من ${agency.name}`}
                                                            onClick={() => {
                                                                if (window.confirm(`إلغاء ربط "${car.name}" من "${agency.name}"؟`)) unlink.mutate({ agencyId: agency.id, carId: car.id });
                                                            }}
                                                            className="hover:text-rose-600"
                                                        >
                                                            <X className="h-3 w-3" />
                                                        </button>
                                                    </Badge>
                                                ))}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-end">
                                            <Button size="sm" variant="ghost" disabled={agencies.length === 0} onClick={() => setLinkDraft({ car })}>
                                                <Link2 className="h-3.5 w-3.5 me-1" /> ربط
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {meta && meta.last_page > 1 && (
                            <div className="flex items-center justify-between px-4 py-3 border-t border-slate-100 text-xs text-slate-600">
                                <span>صفحة {meta.current_page} من {meta.last_page}</span>
                                <div className="flex gap-2">
                                    <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)}>السابق</Button>
                                    <Button size="sm" variant="outline" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>التالي</Button>
                                </div>
                            </div>
                        )}
                    </div>
                ))}

            {agencyModal && <AgencyModal agency={agencyModal.agency} onClose={() => setAgencyModal(null)} />}
            {linkDraft && <LinkModal agencies={agencies} draft={linkDraft} onClose={() => setLinkDraft(null)} />}
        </div>
    );
};
