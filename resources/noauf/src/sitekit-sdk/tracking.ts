/**
 * Sitekit visitor tracking & cookie consent — storefront helpers (generic, copy as-is to any project).
 *
 * Served by Laravel (the usual case): nothing to do. When the "visitor-tracking" module is enabled,
 * the cookie banner, page views and call / WhatsApp clicks work on their own, and leads created
 * through the API are linked to the visitor. Use these helpers for extra events and UI.
 *
 * Hosted elsewhere (another domain): call `loadSitekitTracking()` once at startup.
 */
import { useEffect, useState } from 'react'
import { sitekitHttp } from './client'

export type SkEventProperties = Record<string, string | number | boolean | null | undefined>

export interface SkConsentState {
  necessary: boolean
  analytics: boolean
  marketing: boolean
}

interface SitekitGlobal {
  q?: unknown[][]
  track: (name: string, properties?: SkEventProperties) => void
  identify: (traits: { name?: string; phone?: string; email?: string }) => void
  page: () => void
  visitorId?: () => string | null
  consent?: {
    get: () => SkConsentState
    decided: () => boolean
    open: () => void
    set: (choice: { analytics: boolean; marketing: boolean }) => void
    on: (listener: (state: SkConsentState) => void) => void
  }
}

declare global {
  interface Window {
    Sitekit?: SitekitGlobal
    __SK_TRACKING__?: Record<string, unknown>
  }
}

/** Record an event: `trackEvent('car_view', { name: 'Camry 2025', slug: 'camry-2025' })`. */
export function trackEvent(name: string, properties: SkEventProperties = {}): void {
  try {
    window.Sitekit?.track(name, properties)
  } catch {
    /* tracking never breaks the UI */
  }
}

/** Attach contact details to the visitor (forms that do not create a CRM lead, e.g. newsletter). */
export function identifyVisitor(traits: { name?: string; phone?: string; email?: string }): void {
  try {
    window.Sitekit?.identify(traits)
  } catch {
    /* tracking never breaks the UI */
  }
}

/** Reopen the cookie banner (e.g. "Cookie settings" link in the footer). */
export function openCookieSettings(): void {
  window.Sitekit?.consent?.open()
}

/** Visitor id (null until analytics is allowed). Sent as X-Sitekit-Visitor by ./client.ts. */
export function getVisitorId(): string | null {
  try {
    return window.Sitekit?.visitorId?.() ?? null
  } catch {
    return null
  }
}

/** Current consent, updated live: `const { marketing } = useCookieConsent()`. Null when the module is off. */
export function useCookieConsent(): SkConsentState | null {
  const [state, setState] = useState<SkConsentState | null>(() => window.Sitekit?.consent?.get() ?? null)

  useEffect(() => {
    const listener = (event: Event) => setState((event as CustomEvent<SkConsentState>).detail)
    document.addEventListener('sitekit:consent', listener)
    if (!state && window.Sitekit?.consent) setState(window.Sitekit.consent.get())
    return () => document.removeEventListener('sitekit:consent', listener)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  return state
}

function loadScript(src: string, defer = false): Promise<void> {
  return new Promise((resolve, reject) => {
    const script = document.createElement('script')
    script.src = src
    script.defer = defer
    script.onload = () => resolve()
    script.onerror = () => reject(new Error(`Failed to load ${src}`))
    document.head.appendChild(script)
  })
}

/**
 * Only for storefronts NOT served by Laravel: loads the config and the tracker from the API host.
 * Does nothing when the module is disabled or when Laravel already injected it.
 */
export async function loadSitekitTracking(): Promise<boolean> {
  if (window.__SK_TRACKING__) return true

  try {
    const config = (await sitekitHttp.get<{ data: Record<string, unknown> & { enabled?: boolean } }>('/tracking/config')).data.data
    if (!config?.enabled) return false

    const base = `${(sitekitHttp.defaults.baseURL ?? '/api/v1/store').replace(/\/$/, '')}/tracking`
    window.__SK_TRACKING__ = { ...config, endpoint: base }
    await loadScript(`${base}/core.js`)
    await loadScript(`${base}/tracking.js`, true)
    return true
  } catch {
    return false
  }
}
