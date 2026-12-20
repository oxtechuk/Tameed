import React, { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Copy } from 'lucide-react';
import { Card } from '../../../shared/components/ui/Card';
import { useMobileSettings } from './MobileSettingsForm';

const CodeBlock: React.FC<{ code: string }> = ({ code }) => {
    const { t } = useTranslation('admin');
    const [copied, setCopied] = useState(false);
    return (
        <div className="relative" dir="ltr">
            <pre className="overflow-x-auto rounded-xl bg-slate-900 p-4 text-[12px] leading-relaxed text-slate-100"><code>{code}</code></pre>
            <button type="button" onClick={() => { navigator.clipboard?.writeText(code); setCopied(true); setTimeout(() => setCopied(false), 1500); }}
                className="absolute end-2 top-2 inline-flex items-center gap-1 rounded-md bg-white/10 px-2 py-1 text-[10px] font-semibold text-white hover:bg-white/20">
                <Copy className="h-3 w-3" /> {copied ? t('mobile.copied') : t('mobile.copy')}
            </button>
        </div>
    );
};

const ENDPOINTS: [string, string, string][] = [
    ['GET', '/config', 'ep_config'],
    ['GET', '/home', 'ep_home'],
    ['GET', '/banners?placement=cars', 'ep_banners'],
    ['GET', '/sections/{featured|new_arrivals|best_deals}', 'ep_sections'],
    ['POST', '/devices', 'ep_devices'],
    ['POST', '/analytics/events', 'ep_events'],
    ['POST', '/auth/otp/send', 'ep_otp_send'],
    ['POST', '/auth/otp/verify', 'ep_otp_verify'],
    ['POST', '/auth/logout', 'ep_logout'],
    ['GET | PUT | DELETE', '/me', 'ep_me'],
    ['GET', '/me/favorites', 'ep_favorites'],
    ['POST | DELETE', '/me/favorites/{carId}', 'ep_favorite'],
    ['GET | POST', '/me/bookings', 'ep_bookings'],
];

export const MobileIntegration: React.FC = () => {
    const { t } = useTranslation('admin');
    const { data } = useMobileSettings();
    const mobileApi = data?.integration.mobile_api ?? '/api/v1/mobile';
    const storeApi = data?.integration.store_api ?? '/api/v1/store';

    const client = `// api.ts (Expo): npx expo install expo-secure-store expo-application expo-crypto
import axios from 'axios'
import * as SecureStore from 'expo-secure-store'
import * as Crypto from 'expo-crypto'
import { Platform } from 'react-native'
import Constants from 'expo-constants'

export const MOBILE_API = '${mobileApi}'
export const STORE_API = '${storeApi}'   // cars, filters, brands, offers, calculator, blog

async function deviceId() {
  let id = await SecureStore.getItemAsync('device_id')
  if (!id) { id = Crypto.randomUUID(); await SecureStore.setItemAsync('device_id', id) }
  return id
}

export const http = axios.create({ headers: { Accept: 'application/json' } })
http.interceptors.request.use(async (config) => {
  config.headers['X-Device-Id'] = await deviceId()
  config.headers['X-Platform'] = Platform.OS
  config.headers['X-App-Version'] = Constants.expoConfig?.version ?? '1.0.0'
  config.headers['Accept-Language'] = 'ar'
  const token = await SecureStore.getItemAsync('token')
  if (token) config.headers.Authorization = \`Bearer \${token}\`
  return config
})`;

    const login = `// Login / sign-up with the phone number
await http.post(\`\${MOBILE_API}/auth/otp/send\`, { phone: '0551234567' })
const { data } = await http.post(\`\${MOBILE_API}/auth/otp/verify\`, {
  phone: '0551234567', code: '1234', name: 'Saad', device_name: 'iPhone 15',
})
await SecureStore.setItemAsync('token', data.data.token)`;

    const analytics = `// Analytics: queue events and send them in batches (max 50)
const sessionId = Crypto.randomUUID()   // new id when the app returns after 30+ min in background
await http.post(\`\${MOBILE_API}/analytics/events\`, {
  session_id: sessionId,
  events: [
    { type: 'app_open', ts: Date.now() },
    { type: 'screen_view', screen: 'CarDetails' },
    { type: 'car_view', car_id: 12, name: 'Camry 2025' },
    { type: 'banner_view', banner_id: 3 },
    { type: 'banner_click', banner_id: 3 },
    { type: 'search', name: 'camry' },
    { type: 'whatsapp_click' },
  ],
})

// Push notifications: send the Expo push token once
await http.post(\`\${MOBILE_API}/devices\`, { platform: Platform.OS, push_token: expoPushToken })`;

    const home = `// /home → { blocks: [...] } in the order chosen in the dashboard
// block.type: 'slider' | 'banners' | 'brands' | 'cars'
// banner.action: { type: 'none'|'car'|'brand'|'offer'|'category'|'search'|'screen'|'url', value }
// /config → update: 'none' | 'optional' | 'force', maintenance: { enabled, message }`;

    return (
        <div className="space-y-4">
            <Card title={t('mobile.int_overview')}>
                <p className="text-sm leading-relaxed text-[var(--text-secondary)]">{t('mobile.int_overview_text')}</p>
                <div className="mt-3 grid gap-2 sm:grid-cols-2" dir="ltr">
                    <div className="rounded-lg bg-[var(--surface-secondary)] p-2 text-xs"><span className="font-bold">Mobile API: </span>{mobileApi}</div>
                    <div className="rounded-lg bg-[var(--surface-secondary)] p-2 text-xs"><span className="font-bold">Store API: </span>{storeApi}</div>
                </div>
            </Card>
            <Card title={t('mobile.int_endpoints')} padding="none">
                <div className="overflow-x-auto">
                    <table className="w-full text-xs">
                        <tbody className="divide-y divide-[var(--border-default)]">
                            {ENDPOINTS.map(([method, path, key]) => (
                                <tr key={path + method}>
                                    <td className="whitespace-nowrap px-4 py-2 font-mono text-[11px] font-bold text-[var(--tenant-primary)]" dir="ltr">{method}</td>
                                    <td className="whitespace-nowrap px-4 py-2 font-mono text-[11px]" dir="ltr">{path}</td>
                                    <td className="px-4 py-2 text-[var(--text-secondary)]">{t(`mobile.${key}`)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Card>
            <Card title={t('mobile.int_client')}><CodeBlock code={client} /></Card>
            <Card title={t('mobile.int_login')}><CodeBlock code={login} /></Card>
            <Card title={t('mobile.int_home')}><CodeBlock code={home} /></Card>
            <Card title={t('mobile.int_analytics')}><CodeBlock code={analytics} /></Card>
        </div>
    );
};
