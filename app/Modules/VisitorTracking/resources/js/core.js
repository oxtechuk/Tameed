/*
 * Sitekit consent core (module visitor-tracking). Inlined in <head> before analytics and pixels.
 * - Reads the visitor's saved choice (cookie "sk_consent").
 * - Sets Google Consent Mode v2 defaults before gtag / GTM load.
 * - window.SitekitConsent.whenGranted('marketing', fn) runs fn now or once the visitor accepts
 *   (resources/views/app.blade.php uses it for the Meta / TikTok / Snap pixels).
 * - window.Sitekit queues calls (track / identify / page) made before tracking.js has loaded.
 * Config: window.__SK_TRACKING__ (set just before this file).
 */
(function (w, d) {
  var cfg = w.__SK_TRACKING__ || { mode: 'opt_in', policy_version: '1' };
  if (w.SitekitConsent) return;

  function readChoice() {
    var match = d.cookie.match(/(?:^|; )sk_consent=([^;]*)/);
    if (!match) return null;
    try {
      var value = JSON.parse(decodeURIComponent(match[1]));
      return value && String(value.v) === String(cfg.policy_version) ? value : null;
    } catch (e) {
      return null;
    }
  }

  var choice = readChoice();
  var implied = cfg.mode !== 'opt_in';
  var state = choice ? { analytics: !!choice.a, marketing: !!choice.m } : { analytics: implied, marketing: implied };
  var waiting = [];

  w.dataLayer = w.dataLayer || [];
  function gtag() { w.dataLayer.push(arguments); }
  function flag(granted) { return granted ? 'granted' : 'denied'; }
  function consentMode() {
    return {
      analytics_storage: flag(state.analytics),
      ad_storage: flag(state.marketing),
      ad_user_data: flag(state.marketing),
      ad_personalization: flag(state.marketing),
    };
  }

  var defaults = consentMode();
  defaults.functionality_storage = 'granted';
  defaults.security_storage = 'granted';
  defaults.wait_for_update = 500;
  gtag('consent', 'default', defaults);

  function run(fn) {
    try { fn(); } catch (e) { /* a failing pixel must not break the page */ }
  }

  w.SitekitConsent = {
    /** True once the visitor chose (or the site does not ask: mode "none"). */
    decided: !!choice || cfg.mode === 'none',
    get: function () { return { necessary: true, analytics: state.analytics, marketing: state.marketing }; },
    granted: function (category) { return category === 'necessary' || !!state[category]; },
    whenGranted: function (category, fn) {
      if (this.granted(category)) run(fn);
      else waiting.push([category, fn]);
    },
    /** Internal: called by tracking.js when the visitor decides. */
    _apply: function (next) {
      state = { analytics: !!next.analytics, marketing: !!next.marketing };
      this.decided = true;
      gtag('consent', 'update', consentMode());
      waiting = waiting.filter(function (item) {
        if (state[item[0]]) { run(item[1]); return false; }
        return true;
      });
      try { d.dispatchEvent(new CustomEvent('sitekit:consent', { detail: this.get() })); } catch (e) { /* old browsers */ }
    },
  };

  var sitekit = (w.Sitekit = w.Sitekit || {});
  sitekit.q = sitekit.q || [];
  ['track', 'identify', 'page'].forEach(function (method) {
    sitekit[method] = sitekit[method] || function () {
      sitekit.q.push([method].concat([].slice.call(arguments)));
    };
  });
})(window, document);
