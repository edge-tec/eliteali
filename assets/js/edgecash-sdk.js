/**
 * eliteali.com First-Party Cookieless Direct-Linking & Attribution JS SDK (v2.0)
 *
 * Enables 100% redirect-free campaign tracking compliant with Google Ads,
 * Meta/Facebook Ads, and TikTok Ads while feeding live client-side bot/automation
 * telemetry into the eliteali.com Fraud Detection Engine.
 *
 * Quick Drop-In Usage:
 *   <script src="https://eliteali.com/assets/js/edgecash-sdk.js"
 *           data-campaign="123"
 *           data-domain="https://eliteali.com"
 *           data-cookie-days="30"
 *           async></script>
 *
 * CTA Auto-Decoration:
 *   <a href="https://advertiser.com/?cid={click_id}" data-ec-cta>Get Offer</a>
 *
 * Conversion Firing (Thank-You Page):
 *   EdgeCashSDK.trackConversion({ payout: 25.00, txid: 'ORD-991', goal: 'sale' });
 */
(function (win, doc) {
  'use strict';

  var STORAGE_KEY = 'ec_click_id';
  var COOKIE_KEY  = 'ec_click_id';
  var tStart = (win.performance && performance.now) ? performance.now() : Date.now();

  function getScriptTag() {
    if (doc.currentScript) return doc.currentScript;
    var scripts = doc.getElementsByTagName('script');
    for (var i = scripts.length - 1; i >= 0; i--) {
      if ((scripts[i].src || '').indexOf('edgecash-sdk.js') !== -1) return scripts[i];
    }
    return null;
  }

  function parseQuery(search) {
    var out = {};
    var q = (search || win.location.search || '').replace(/^\?/, '');
    if (!q) return out;
    var safeDecode = function (s) {
      try { return decodeURIComponent(s.replace(/\+/g, ' ')); } catch (e) { return s; }
    };
    q.split('&').forEach(function (pair) {
      if (!pair) return;
      var idx = pair.indexOf('=');
      var k = safeDecode(idx >= 0 ? pair.slice(0, idx) : pair);
      var v = idx >= 0 ? safeDecode(pair.slice(idx + 1)) : '';
      if (k) out[k] = v;
    });
    return out;
  }

  function setCookie(name, value, days) {
    try {
      var exp = new Date(Date.now() + (days || 30) * 86400000).toUTCString();
      var secure = win.location.protocol === 'https:' ? '; Secure' : '';
      doc.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + exp + '; path=/; SameSite=Lax' + secure;
    } catch (e) {}
  }

  function getCookie(name) {
    try {
      var parts = ('; ' + doc.cookie).split('; ' + name + '=');
      if (parts.length === 2) return decodeURIComponent(parts.pop().split(';').shift());
    } catch (e) {}
    return '';
  }

  function saveClickId(cid, days) {
    if (!cid) return;
    setCookie(COOKIE_KEY, cid, days || 30);
    try { win.localStorage.setItem(STORAGE_KEY, cid); } catch (e) {}
  }

  function readClickId() {
    var qs = parseQuery();
    if (qs.ec_click_id) return qs.ec_click_id;
    var ck = getCookie(COOKIE_KEY);
    if (ck) return ck;
    try { return win.localStorage.getItem(STORAGE_KEY) || ''; } catch (e) { return ''; }
  }

  function collectBotTelemetry() {
    var nav = win.navigator || {};
    var scr = win.screen || {};
    var tz = '';
    try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
    var hasAutoHooks = !!(
      nav.webdriver ||
      win.__playwright || win.__pw_manual || win.__nightmare ||
      win._phantom || win.callPhantom || win.domAutomation || win.domAutomationController ||
      (doc.documentElement && doc.documentElement.getAttribute('webdriver'))
    );
    var elapsed = ((win.performance && performance.now) ? performance.now() : Date.now()) - tStart;
    return {
      webdriver: hasAutoHooks ? 1 : 0,
      screen: (scr.width || 0) + 'x' + (scr.height || 0),
      tz: tz,
      plugins: nav.plugins ? nav.plugins.length : 0,
      js_exec_ms: Math.max(0, Math.round(elapsed))
    };
  }

  function decorateCtaLinks(clickId, offerUrl) {
    if (!clickId && !offerUrl) return;
    var links = doc.querySelectorAll('a[data-ec-cta], a[data-edgecash-cta], a[href*="{click_id}"]');
    for (var i = 0; i < links.length; i++) {
      var a = links[i];
      var href = a.getAttribute('href') || '';
      if (href === '' || href === '#') {
        if (offerUrl) a.setAttribute('href', offerUrl);
      } else if (clickId) {
        if (href.indexOf('{click_id}') !== -1) {
          a.setAttribute('href', href.replace(/\{click_id\}/g, encodeURIComponent(clickId)));
        } else if (href.indexOf('click_id=') === -1) {
          a.setAttribute('href', href + (href.indexOf('?') === -1 ? '?' : '&') + 'click_id=' + encodeURIComponent(clickId));
        }
      }
    }
  }

  var EdgeCashSDK = {
    version: '2.0.0',
    config: { domain: '', campaign: '', smartlink: '', cookieDays: 30 },
    clickId: readClickId(),
    offerUrl: '',

    init: function (opts) {
      opts = opts || {};
      this.config.domain     = (opts.domain || this.config.domain || '').replace(/\/+$/, '');
      this.config.campaign   = opts.campaign || this.config.campaign || '';
      this.config.smartlink  = opts.smartlink || this.config.smartlink || '';
      this.config.cookieDays = parseInt(opts.cookieDays || this.config.cookieDays || 30, 10) || 30;

      if (!this.config.domain) {
        var tag = getScriptTag();
        if (tag && tag.src) {
          try { this.config.domain = new URL(tag.src).origin; } catch (e) {}
        }
      }
      if (!this.config.domain || (!this.config.campaign && !this.config.smartlink)) return;

      var q = parseQuery();
      var tele = collectBotTelemetry();
      var payload = {
        campaign_id: this.config.campaign || undefined,
        smartlink: this.config.smartlink || undefined,
        sub1: q.sub1 || q.s1 || undefined,
        sub2: q.sub2 || q.s2 || undefined,
        sub3: q.sub3 || q.s3 || undefined,
        sub4: q.sub4 || q.s4 || undefined,
        sub5: q.sub5 || q.s5 || undefined,
        click_id: q.click_id || q.cid || q.aff_click_id || undefined,
        utm_source: q.utm_source || undefined,
        utm_medium: q.utm_medium || undefined,
        traffic_source: q.traffic_source || q.utm_source || q.source || undefined,
        fbclid: q.fbclid || undefined,
        gclid: q.gclid || undefined,
        ttclid: q.ttclid || undefined,
        twclid: q.twclid || undefined,
        referrer: doc.referrer || undefined,
        webdriver: tele.webdriver,
        screen: tele.screen,
        tz: tele.tz,
        plugins: tele.plugins,
        js_exec_ms: tele.js_exec_ms
      };

      var self = this;
      var url = this.config.domain + '/track/direct.php';
      if (win.fetch) {
        win.fetch(url, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload),
          keepalive: true
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (data && data.click_id) {
            self.clickId = data.click_id;
            saveClickId(data.click_id, self.config.cookieDays);
          }
          if (data && data.offer_url) {
            self.offerUrl = data.offer_url;
          }
          decorateCtaLinks(self.clickId, self.offerUrl);
          if (typeof opts.onReady === 'function') opts.onReady(data);
          try {
            win.dispatchEvent(new CustomEvent('edgecash:ready', { detail: data }));
          } catch (e) {}
        })
        .catch(function () {});
      }
    },

    getClickId: function () {
      return this.clickId || readClickId();
    },

    trackConversion: function (opts) {
      opts = opts || {};
      var cid = opts.click_id || this.getClickId();
      if (!cid || !this.config.domain) return false;
      var qs = ['click_id=' + encodeURIComponent(cid)];
      if (opts.payout !== undefined) qs.push('payout=' + encodeURIComponent(opts.payout));
      if (opts.txid)   qs.push('transaction_id=' + encodeURIComponent(opts.txid));
      if (opts.goal)   qs.push('goal=' + encodeURIComponent(opts.goal));
      if (opts.token)  qs.push('token=' + encodeURIComponent(opts.token));
      var pbUrl = this.config.domain + '/postback/?' + qs.join('&');
      if (win.navigator && typeof navigator.sendBeacon === 'function') {
        return navigator.sendBeacon(pbUrl);
      }
      var img = new Image();
      img.src = pbUrl;
      return true;
    }
  };

  win.EdgeCashSDK = EdgeCashSDK;
  win.EdgeCash = {
    version: EdgeCashSDK.version,
    init: function (o) { return EdgeCashSDK.init(o); },
    getClickId: function () { return EdgeCashSDK.getClickId(); },
    conversion: function (o) { return EdgeCashSDK.trackConversion(o); },
    trackConversion: function (o) { return EdgeCashSDK.trackConversion(o); }
  };

  // Auto-init if script tag carries data-campaign or data-smartlink
  var scriptEl = getScriptTag();
  if (scriptEl) {
    var autoCamp = scriptEl.getAttribute('data-campaign') || '';
    var autoSl   = scriptEl.getAttribute('data-smartlink') || '';
    var autoDom  = scriptEl.getAttribute('data-domain') || '';
    var autoDays = scriptEl.getAttribute('data-cookie-days') || '30';
    if (autoCamp || autoSl) {
      var boot = function () {
        EdgeCashSDK.init({ domain: autoDom, campaign: autoCamp, smartlink: autoSl, cookieDays: autoDays });
      };
      if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', boot);
      } else {
        boot();
      }
    }
  }
})(window, document);
