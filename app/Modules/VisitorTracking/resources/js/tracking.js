/*
 * Sitekit visitor tracking + cookie banner (module visitor-tracking). Loaded deferred after core.js.
 *
 * Automatic: page views (also SPA navigation), phone / WhatsApp / outbound link clicks,
 * any element with data-sk-track="event_name" (extra data-sk-* attributes become properties).
 *
 * Manual (any frontend):
 *   Sitekit.track('car_view', { name: 'Camry 2025', slug: 'camry-2025' })
 *   Sitekit.identify({ name, phone, email })
 *   Sitekit.consent.open()            // reopen the cookie banner (e.g. from a footer link)
 *   Sitekit.consent.on(fn)            // fn({ necessary, analytics, marketing }) on every change
 *   Sitekit.visitorId()               // send as X-Sitekit-Visitor from storefronts on another origin
 */
(function (w, d) {
  'use strict';

  var cfg = w.__SK_TRACKING__;
  var consent = w.SitekitConsent;
  if (!cfg || !consent || w.Sitekit && w.Sitekit.__ready) return;

  var api = String(cfg.endpoint || '/api/v1/store/tracking').replace(/\/$/, '');
  var SESSION_TIMEOUT = 30 * 60 * 1000;
  var CONSENT_DAYS = 180;
  var VISITOR_DAYS = 365;

  /* ---------- cookies & ids ---------- */

  function getCookie(name) {
    var match = d.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : null;
  }

  function setCookie(name, value, days) {
    var expires = '';
    if (days) {
      var date = new Date();
      date.setTime(date.getTime() + days * 864e5);
      expires = ';expires=' + date.toUTCString();
    }
    var secure = location.protocol === 'https:' ? ';Secure' : '';
    d.cookie = name + '=' + encodeURIComponent(value) + expires + ';path=/;SameSite=Lax' + secure;
  }

  function deleteCookie(name) {
    d.cookie = name + '=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/;SameSite=Lax';
  }

  function uuid() {
    if (w.crypto && typeof w.crypto.randomUUID === 'function') return w.crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
      var r = (Math.random() * 16) | 0;
      return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
    });
  }

  /** The visitor id cookie exists only while analytics is allowed. */
  function visitorId(create) {
    var id = getCookie('sk_vid');
    if (!id && create) id = uuid();
    if (id && create) setCookie('sk_vid', id, VISITOR_DAYS);
    return id;
  }

  /** Session: same id until 30 minutes without activity (cookie ends with the browser). */
  function sessionId() {
    var raw = getCookie('sk_sid') || '';
    var parts = raw.split('.');
    var id = parts[0];
    if (!id || !parts[1] || Date.now() - Number(parts[1]) > SESSION_TIMEOUT) id = uuid();
    setCookie('sk_sid', id + '.' + Date.now());
    return id;
  }

  /* ---------- traffic source of this page load ---------- */

  var landingContext = (function () {
    var params = new URLSearchParams(location.search);
    var context = {
      landing: location.pathname,
      referrer: d.referrer || undefined,
      language: (d.documentElement.lang || navigator.language || '').slice(0, 10),
    };
    ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'].forEach(function (key) {
      var value = params.get(key);
      if (value) context[key] = value.slice(0, 250);
    });
    // Sent as "param=value" so the server can tell the ad platform from the parameter name.
    var clickIds = ['gclid', 'wbraid', 'gbraid', 'fbclid', 'ttclid', 'sccid', 'sc_clickid', 'twclid', 'msclkid'];
    for (var i = 0; i < clickIds.length; i++) {
      var clickId = params.get(clickIds[i]);
      if (clickId) { context.click_id = (clickIds[i] + '=' + clickId).slice(0, 500); break; }
    }
    return context;
  })();

  /* ---------- queue & sending ---------- */

  var queue = [];
  var timer = null;

  function trackingAllowed() {
    return cfg.enabled !== false && consent.granted('analytics');
  }

  function excluded(path) {
    var list = (cfg.tracking && cfg.tracking.exclude_paths) || [];
    for (var i = 0; i < list.length; i++) {
      if (list[i] && path.indexOf(list[i]) === 0) return true;
    }
    return false;
  }

  function push(event) {
    if (!trackingAllowed() || excluded(location.pathname)) return;
    event.ts = Date.now();
    event.path = event.path || location.pathname;
    queue.push(event);
    if (queue.length >= 10) flush(false);
    else {
      clearTimeout(timer);
      timer = setTimeout(function () { flush(false); }, 2500);
    }
  }

  function post(path, body, beacon) {
    var json = JSON.stringify(body);
    if (beacon && navigator.sendBeacon) {
      try {
        if (navigator.sendBeacon(api + path, new Blob([json], { type: 'application/json' }))) return;
      } catch (e) { /* fall back to fetch */ }
    }
    if (!w.fetch) return;
    w.fetch(api + path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: json,
      keepalive: true,
      credentials: 'same-origin',
    }).catch(function () { /* tracking never surfaces errors */ });
  }

  function flush(beacon) {
    clearTimeout(timer);
    if (!queue.length || !trackingAllowed()) { queue = []; return; }
    while (queue.length) {
      post('/collect', {
        visitor_id: visitorId(true),
        session_id: sessionId(),
        sent_at: Date.now(),
        consent: consent.get(),
        context: landingContext,
        events: queue.splice(0, 30),
      }, beacon);
    }
  }

  /* ---------- automatic events ---------- */

  var lastPath = null;

  function page() {
    if (!cfg.tracking || cfg.tracking.page_views === false) return;
    var path = location.pathname;
    if (path === lastPath) return;
    lastPath = path;
    // Let the SPA set the new <title> first.
    setTimeout(function () { push({ type: 'page_view', path: path, title: d.title.slice(0, 250) }); }, 400);
  }

  ['pushState', 'replaceState'].forEach(function (method) {
    var original = history[method];
    if (typeof original !== 'function') return;
    history[method] = function () {
      var result = original.apply(this, arguments);
      setTimeout(page, 0);
      return result;
    };
  });
  w.addEventListener('popstate', page);

  function eventName(value) {
    return String(value || '').toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 40);
  }

  function dataProperties(element) {
    var properties = {};
    for (var key in element.dataset) {
      if (key.indexOf('sk') === 0 && key !== 'skTrack' && key !== 'skName') {
        var name = key.slice(2);
        properties[name.charAt(0).toLowerCase() + name.slice(1)] = String(element.dataset[key]).slice(0, 250);
      }
    }
    return properties;
  }

  d.addEventListener('click', function (event) {
    if (!cfg.tracking || cfg.tracking.clicks === false || !event.target || !event.target.closest) return;

    var tracked = event.target.closest('[data-sk-track]');
    if (tracked) {
      push({
        type: eventName(tracked.getAttribute('data-sk-track')) || 'click',
        name: (tracked.getAttribute('data-sk-name') || tracked.textContent || '').trim().slice(0, 150),
        properties: dataProperties(tracked),
      });
      return;
    }

    var link = event.target.closest('a[href]');
    if (!link) return;
    var href = link.getAttribute('href') || '';

    if (/^tel:/i.test(href)) push({ type: 'call_click', name: href.slice(4) });
    else if (/wa\.me|api\.whatsapp\.com|web\.whatsapp\.com|^whatsapp:/i.test(href)) push({ type: 'whatsapp_click', name: href.slice(0, 150) });
    else if (/^mailto:/i.test(href)) push({ type: 'email_click', name: href.slice(7) });
    else if (link.host && link.host !== location.host && /^https?:/i.test(link.href)) push({ type: 'outbound_click', name: link.host });
  }, true);

  // Leaving or hiding the tab: send what is queued (and keep the session alive).
  d.addEventListener('visibilitychange', function () {
    if (d.visibilityState === 'hidden') {
      if (trackingAllowed() && lastPath) queue.push({ type: 'heartbeat', ts: Date.now(), path: location.pathname });
      flush(true);
    }
  });
  w.addEventListener('pagehide', function () { flush(true); });

  /* ---------- cookie banner ---------- */

  var banner = null;
  var reopenButton = null;

  function language() {
    return (d.documentElement.lang || 'ar').slice(0, 2) === 'en' ? 'en' : 'ar';
  }

  function texts() {
    return (cfg.texts && (cfg.texts[language()] || cfg.texts.ar)) || {};
  }

  function isRtl() {
    var dir = (d.documentElement.dir || '').toLowerCase();
    return dir ? dir === 'rtl' : language() === 'ar';
  }

  function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function injectStyles() {
    if (d.getElementById('sk-cc-style')) return;
    var color = /^#[0-9a-f]{6}$/i.test((cfg.banner || {}).primary_color || '') ? cfg.banner.primary_color : '#1877F2';
    var style = d.createElement('style');
    style.id = 'sk-cc-style';
    style.textContent = [
      '.sk-cc{position:fixed;z-index:2147483000;font-family:inherit;color:#0f172a;line-height:1.6;--sk-cc:' + color + '}',
      '.sk-cc *{box-sizing:border-box}',
      '.sk-cc--bottom{inset-inline:16px;bottom:16px;display:flex;justify-content:center}',
      '.sk-cc--bottom-start{inset-inline-start:16px;bottom:16px;max-width:420px}',
      '.sk-cc--center{inset:0;display:flex;align-items:center;justify-content:center;background:rgba(15,23,42,.45);padding:16px}',
      '.sk-cc__box{background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 20px 50px rgba(15,23,42,.18);padding:18px 20px;max-width:760px;width:100%}',
      '.sk-cc__title{font-weight:800;font-size:15px;margin:0 0 4px}',
      '.sk-cc__text{font-size:13px;color:#475569;margin:0}',
      '.sk-cc__text a{color:var(--sk-cc);font-weight:700;text-decoration:underline}',
      '.sk-cc__actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}',
      '.sk-cc__btn{border:1px solid #cbd5e1;background:#fff;color:#0f172a;border-radius:10px;padding:8px 16px;font:inherit;font-size:13px;font-weight:700;cursor:pointer}',
      '.sk-cc__btn:hover{background:#f8fafc}',
      '.sk-cc__btn--primary{background:var(--sk-cc);border-color:var(--sk-cc);color:#fff}',
      '.sk-cc__btn--primary:hover{background:var(--sk-cc);filter:brightness(1.08)}',
      '.sk-cc__btn--link{border-color:transparent;background:transparent;color:#475569;text-decoration:underline}',
      '.sk-cc__prefs{margin-top:12px;display:none;border-top:1px solid #e2e8f0;padding-top:10px}',
      '.sk-cc--open .sk-cc__prefs{display:block}',
      '.sk-cc__row{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:8px 0}',
      '.sk-cc__row strong{font-size:13px}',
      '.sk-cc__row p{margin:2px 0 0;font-size:12px;color:#64748b}',
      '.sk-cc__switch{position:relative;flex:none;width:40px;height:22px}',
      '.sk-cc__switch input{opacity:0;width:0;height:0;position:absolute}',
      '.sk-cc__slider{position:absolute;inset:0;background:#cbd5e1;border-radius:22px;transition:.2s;cursor:pointer}',
      '.sk-cc__slider:before{content:"";position:absolute;height:16px;width:16px;inset-inline-start:3px;top:3px;background:#fff;border-radius:50%;transition:.2s}',
      '.sk-cc__switch input:checked+.sk-cc__slider{background:var(--sk-cc)}',
      '.sk-cc__switch input:checked+.sk-cc__slider:before{transform:translateX(18px)}',
      '[dir=rtl] .sk-cc__switch input:checked+.sk-cc__slider:before{transform:translateX(-18px)}',
      '.sk-cc__switch input:disabled+.sk-cc__slider{opacity:.6;cursor:not-allowed}',
      '.sk-cc-reopen{position:fixed;z-index:2147482999;bottom:16px;inset-inline-start:16px;width:40px;height:40px;border-radius:50%;border:1px solid #e2e8f0;background:#fff;box-shadow:0 6px 18px rgba(15,23,42,.15);cursor:pointer;font-size:19px;line-height:1;display:flex;align-items:center;justify-content:center}',
      '@media (max-width:640px){.sk-cc--bottom,.sk-cc--bottom-start{inset-inline:8px;bottom:8px;max-width:none}.sk-cc__actions .sk-cc__btn{flex:1 1 auto}}',
    ].join('');
    d.head.appendChild(style);
  }

  function toggleRow(key, label, description, checked, disabled) {
    return '<div class="sk-cc__row"><div><strong>' + escapeHtml(label) + '</strong><p>' + escapeHtml(description) + '</p></div>' +
      '<label class="sk-cc__switch"><input type="checkbox" data-sk-cc="' + key + '"' + (checked ? ' checked' : '') + (disabled ? ' disabled' : '') +
      ' aria-label="' + escapeHtml(label) + '"><span class="sk-cc__slider"></span></label></div>';
  }

  function openBanner(showPreferences) {
    closeBanner();
    injectStyles();
    var t = texts();
    var current = consent.get();
    var position = ((cfg.banner || {}).position) || 'bottom';
    var policyUrl = (cfg.banner || {}).policy_url;
    var noticeOnly = cfg.mode === 'none';

    banner = d.createElement('div');
    banner.className = 'sk-cc sk-cc--' + position + (showPreferences ? ' sk-cc--open' : '');
    banner.setAttribute('dir', isRtl() ? 'rtl' : 'ltr');
    banner.setAttribute('role', 'dialog');
    banner.setAttribute('aria-live', 'polite');
    banner.setAttribute('aria-label', t.title || 'Cookies');
    banner.innerHTML =
      '<div class="sk-cc__box">' +
      '<p class="sk-cc__title">' + escapeHtml(t.title) + '</p>' +
      '<p class="sk-cc__text">' + escapeHtml(t.text) +
      (policyUrl ? ' <a href="' + escapeHtml(policyUrl) + '">' + escapeHtml(t.policy_link) + '</a>' : '') + '</p>' +
      '<div class="sk-cc__prefs">' +
      toggleRow('necessary', t.necessary_label, t.necessary_desc, true, true) +
      toggleRow('analytics', t.analytics_label, t.analytics_desc, current.analytics, false) +
      toggleRow('marketing', t.marketing_label, t.marketing_desc, current.marketing, false) +
      '</div>' +
      '<div class="sk-cc__actions">' +
      '<button type="button" class="sk-cc__btn sk-cc__btn--primary" data-sk-cc-action="accept_all">' + escapeHtml(t.accept) + '</button>' +
      (noticeOnly ? '' : '<button type="button" class="sk-cc__btn" data-sk-cc-action="reject_all">' + escapeHtml(t.reject) + '</button>') +
      '<button type="button" class="sk-cc__btn sk-cc__btn--link" data-sk-cc-action="customize">' + escapeHtml(t.customize) + '</button>' +
      '<button type="button" class="sk-cc__btn" data-sk-cc-action="save" style="display:' + (showPreferences ? 'inline-block' : 'none') + '">' + escapeHtml(t.save) + '</button>' +
      '</div></div>';

    banner.addEventListener('click', function (event) {
      var button = event.target.closest && event.target.closest('[data-sk-cc-action]');
      if (!button) return;
      var action = button.getAttribute('data-sk-cc-action');
      if (action === 'customize') {
        banner.classList.add('sk-cc--open');
        banner.querySelector('[data-sk-cc-action="save"]').style.display = 'inline-block';
        return;
      }
      if (action === 'accept_all') decide({ analytics: true, marketing: true }, 'accept_all');
      else if (action === 'reject_all') decide({ analytics: false, marketing: false }, 'reject_all');
      else if (action === 'save') {
        decide({
          analytics: banner.querySelector('[data-sk-cc="analytics"]').checked,
          marketing: banner.querySelector('[data-sk-cc="marketing"]').checked,
        }, 'custom');
      }
    });

    (d.body || d.documentElement).appendChild(banner);
    if (reopenButton) reopenButton.style.display = 'none';
  }

  function closeBanner() {
    if (banner && banner.parentNode) banner.parentNode.removeChild(banner);
    banner = null;
    if (reopenButton) reopenButton.style.display = 'flex';
  }

  function showReopenButton() {
    if (!(cfg.banner || {}).show_reopen_button || reopenButton || cfg.mode === 'none') return;
    injectStyles();
    reopenButton = d.createElement('button');
    reopenButton.type = 'button';
    reopenButton.className = 'sk-cc-reopen';
    reopenButton.setAttribute('aria-label', texts().settings_button || 'Cookies');
    reopenButton.title = texts().settings_button || 'Cookies';
    reopenButton.textContent = '🍪';
    reopenButton.addEventListener('click', function () { openBanner(true); });
    (d.body || d.documentElement).appendChild(reopenButton);
  }

  function decide(choice, action) {
    var hadAnalytics = consent.granted('analytics');
    setCookie('sk_consent', JSON.stringify({ v: String(cfg.policy_version), a: choice.analytics ? 1 : 0, m: choice.marketing ? 1 : 0, t: Date.now() }), CONSENT_DAYS);
    consent._apply(choice);

    if (!choice.analytics) {
      queue = [];
      deleteCookie('sk_vid');
      deleteCookie('sk_sid');
    }

    post('/consent', {
      visitor_id: choice.analytics ? visitorId(true) : (getCookie('sk_vid') || undefined),
      action: action,
      analytics: !!choice.analytics,
      marketing: !!choice.marketing,
      policy_version: String(cfg.policy_version),
    }, false);

    closeBanner();
    showReopenButton();

    // Accepted now: count the page the visitor is on.
    if (choice.analytics && !hadAnalytics) {
      lastPath = null;
      page();
    }
  }

  /* ---------- public API ---------- */

  var sitekit = (w.Sitekit = w.Sitekit || {});
  var pending = Array.isArray(sitekit.q) ? sitekit.q : [];

  sitekit.__ready = true;
  sitekit.q = [];
  sitekit.track = function (name, properties) {
    var props = properties && typeof properties === 'object' ? properties : {};
    var clean = {};
    for (var key in props) {
      if (Object.prototype.hasOwnProperty.call(props, key) && key !== 'name' && (props[key] === null || typeof props[key] !== 'object')) clean[key] = props[key];
    }
    push({ type: eventName(name) || 'custom', name: props.name != null ? String(props.name).slice(0, 150) : undefined, properties: clean });
  };
  sitekit.page = function () { lastPath = null; page(); };
  sitekit.identify = function (traits) {
    if (!trackingAllowed() || !traits) return;
    post('/identify', { visitor_id: visitorId(true), name: traits.name, phone: traits.phone, email: traits.email }, false);
  };
  sitekit.visitorId = function () { return trackingAllowed() ? visitorId(false) : null; };
  sitekit.flush = function () { flush(false); };
  sitekit.consent = {
    get: function () { return consent.get(); },
    decided: function () { return !!consent.decided; },
    open: function () { openBanner(true); },
    set: function (choice) { decide({ analytics: !!(choice && choice.analytics), marketing: !!(choice && choice.marketing) }, 'custom'); },
    on: function (fn) {
      d.addEventListener('sitekit:consent', function (event) { fn(event.detail); });
    },
  };

  pending.forEach(function (call) {
    if (call && typeof sitekit[call[0]] === 'function') sitekit[call[0]].apply(sitekit, call.slice(1));
  });

  /* ---------- start ---------- */

  function start() {
    if (cfg.enabled === false) return;
    if (!consent.decided && cfg.mode !== 'none') openBanner(false);
    else showReopenButton();
    page();
  }

  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', start);
  else start();
})(window, document);
