import React from 'react';
import { useTranslation } from 'react-i18next';
import { AlertTriangle, LayoutDashboard, RotateCcw, Users } from 'lucide-react';
import { useBranding } from '../../context/BrandingContext';

/** Dark tones only: the sidebar text and icons are light. */
const PRESETS = ['#002F29', '#0F172A', '#1E293B', '#111827', '#1E3A8A', '#312E81', '#4C1D95', '#7F1D1D', '#14532D', '#3F3F46'];

const HEX = /^#[0-9a-fA-F]{6}$/;

/** WCAG relative luminance, used to warn when the light sidebar text would be hard to read. */
const luminance = (hex: string): number => {
    const channel = (offset: number): number => {
        const value = parseInt(hex.slice(offset, offset + 2), 16) / 255;
        return value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    };
    return 0.2126 * channel(1) + 0.7152 * channel(3) + 0.0722 * channel(5);
};

interface Props {
    /** Saved value of the `admin_sidebar_color` setting; empty = company default. */
    value: string;
    onChange: (color: string) => void;
}

/** Settings → Appearance: background color of the admin sidebar (setting `admin_sidebar_color`). */
export const SidebarColorPicker: React.FC<Props> = ({ value, onChange }) => {
    const { t } = useTranslation('admin');
    const { branding } = useBranding();
    const isCustom = HEX.test(value);
    const color = isCustom ? value : branding.sidebar_bg_color;
    const isTooLight = HEX.test(color) && luminance(color) > 0.35;

    return (
        <div className="p-3.5 rounded-xl bg-slate-50 border border-slate-200/60">
            <div className="flex flex-col md:flex-row gap-4">
                <div className="flex-1 space-y-3">
                    <div>
                        <span className="block text-xs font-semibold text-slate-700">{t('settings.appearance.sidebar_color')}</span>
                        <p className="text-[10px] text-slate-400 mt-0.5">{t('settings.appearance.sidebar_color_hint')}</p>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        {PRESETS.map((preset) => (
                            <button
                                key={preset}
                                type="button"
                                title={preset}
                                onClick={() => onChange(preset)}
                                style={{ backgroundColor: preset }}
                                className={`h-7 w-7 rounded-lg border-2 transition cursor-pointer ${
                                    color.toLowerCase() === preset.toLowerCase() ? 'border-[var(--tenant-secondary)] ring-2 ring-slate-400' : 'border-white/40'
                                }`}
                            />
                        ))}
                    </div>

                    <div className="flex items-center gap-2">
                        <input
                            type="color"
                            value={HEX.test(color) ? color : '#002F29'}
                            onChange={(e) => onChange(e.target.value)}
                            className="w-9 h-9 rounded-lg border border-slate-300 cursor-pointer p-0.5 shrink-0"
                        />
                        <input
                            type="text"
                            dir="ltr"
                            value={value}
                            onChange={(e) => onChange(e.target.value.trim())}
                            placeholder={branding.sidebar_bg_color}
                            maxLength={7}
                            className="w-32 px-3 py-2 rounded-lg border border-slate-300 text-xs font-mono"
                        />
                        {isCustom && (
                            <button
                                type="button"
                                onClick={() => onChange('')}
                                className="inline-flex items-center gap-1 px-2.5 py-2 rounded-lg text-[11px] font-semibold bg-white border border-slate-300 hover:bg-slate-100 text-slate-700 cursor-pointer"
                            >
                                <RotateCcw className="w-3.5 h-3.5" />
                                {t('settings.appearance.sidebar_color_reset')}
                            </button>
                        )}
                    </div>

                    {value !== '' && !isCustom && (
                        <p className="text-[11px] text-red-600">{t('settings.appearance.sidebar_color_invalid')}</p>
                    )}
                    {isTooLight && (
                        <p className="flex items-center gap-1.5 text-[11px] text-amber-700">
                            <AlertTriangle className="w-3.5 h-3.5 shrink-0" />
                            {t('settings.appearance.sidebar_color_light_warning')}
                        </p>
                    )}
                </div>

                {/* Mini preview of the sidebar with the chosen color */}
                <div className="w-full md:w-48 shrink-0 rounded-lg overflow-hidden border border-slate-300 p-2.5 space-y-1.5" style={{ backgroundColor: color }}>
                    <div className="h-2.5 w-16 rounded bg-white/70 mb-3" />
                    <div className="flex items-center gap-2 px-2 py-1.5 rounded-md bg-[var(--tenant-primary)] text-white text-[11px] font-semibold">
                        <LayoutDashboard className="w-3.5 h-3.5" />
                        {t('settings.appearance.sidebar_color_preview_active')}
                    </div>
                    <div className="flex items-center gap-2 px-2 py-1.5 text-slate-300 text-[11px]">
                        <Users className="w-3.5 h-3.5" />
                        {t('settings.appearance.sidebar_color_preview_item')}
                    </div>
                </div>
            </div>
        </div>
    );
};

export default SidebarColorPicker;
