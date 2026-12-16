/**
 * EdgeCash Universal Direct / No-Redirect Tracking SDK
 * Enables 100% compliant tracking for Google Ads, Facebook Ads, TikTok Ads & Prelanders.
 */
(function (window, document) {
    'use strict';

    var EdgeCash = {
        version: '2.0.0',
        clickId: null,
        offerUrl: null,
        config: {
            trackerUrl: '', // Auto-detected from script src or custom set
            campaignId: null,
            smartlink: null,
            autoBindCta: true,
            storageKey: '_ec_click_id'
        },

        init: function (options) {
            options = options || {};
            for (var key in options) {
                if (options.hasOwnProperty(key)) {
                    this.config[key] = options[key];
                }
            }

            // Detect trackerUrl from script tag if not provided
            if (!this.config.trackerUrl) {
                var scripts = document.getElementsByTagName('script');
                for (var i = 0; i < scripts.length; i++) {
                    var src = scripts[i].src || '';
                    if (src.indexOf('edgecash-direct.js') !== -1) {
                        this.config.trackerUrl = src.split('/assets/js/edgecash-direct.js')[0];
                        break;
                    }
                }
            }

            // Read dataset attributes from script tag if available
            var currentScript = document.currentScript;
            if (currentScript && currentScript.dataset) {
                if (currentScript.dataset.campaign || currentScript.dataset.campaignId) {
                    this.config.campaignId = currentScript.dataset.campaign || currentScript.dataset.campaignId;
                }
                if (currentScript.dataset.smartlink) {
                    this.config.smartlink = currentScript.dataset.smartlink;
                }
            }

            // Read parameters from current page URL
            var urlParams = this.getUrlParams();
            var campId = this.config.campaignId || urlParams['camp'] || urlParams['campaign_id'] || urlParams['c'] || urlParams['slug'];
            var smartlink = this.config.smartlink || urlParams['smartlink'] || urlParams['s'];

            // Check if already tracked in this session
            var cachedClickId = null;
            try { cachedClickId = sessionStorage.getItem(this.config.storageKey); } catch (e) {}
            if (cachedClickId) {
                this.clickId = cachedClickId;
                this.updateCtaLinks();
            }

            if (campId || smartlink) {
                this.trackClick(campId, smartlink, urlParams);
            }
        },

        getUrlParams: function () {
            var params = {};
            var search = window.location.search.substring(1);
            if (!search) return params;
            var pairs = search.split('&');
            var safeDecode = function (s) {
                try { return decodeURIComponent(s.replace(/\+/g, ' ')); } catch (e) { return s; }
            };
            for (var i = 0; i < pairs.length; i++) {
                var parts = pairs[i].split('=');
                if (parts[0]) {
                    params[safeDecode(parts[0])] = safeDecode(parts.slice(1).join('=') || '');
                }
            }
            return params;
        },

        trackClick: function (campId, smartlink, urlParams) {
            var self = this;
            var endpoint = (this.config.trackerUrl || '') + '/track/direct.php';
            var payload = {
                campaign_id: campId,
                smartlink: smartlink,
                sub1: urlParams['sub1'] || urlParams['source'] || urlParams['s1'] || null,
                sub2: urlParams['sub2'] || urlParams['s2'] || null,
                sub3: urlParams['sub3'] || urlParams['s3'] || null,
                sub4: urlParams['sub4'] || urlParams['s4'] || null,
                sub5: urlParams['sub5'] || urlParams['s5'] || null,
                click_id: urlParams['click_id'] || urlParams['aff_click_id'] || urlParams['cid'] || null,
                traffic_source: urlParams['traffic_source'] || urlParams['utm_source'] || null,
                utm_source: urlParams['utm_source'] || null,
                utm_medium: urlParams['utm_medium'] || null,
                fbclid: urlParams['fbclid'] || null,
                gclid: urlParams['gclid'] || null,
                ttclid: urlParams['ttclid'] || null,
                twclid: urlParams['twclid'] || null,
                ref: document.referrer || null,
            };

            var xhr = new XMLHttpRequest();
            xhr.open('POST', endpoint, true);
            xhr.setRequestHeader('Content-Type', 'application/json');
            xhr.onreadystatechange = function () {
                if (xhr.readyState === 4 && xhr.status === 200) {
                    try {
                        var res = JSON.parse(xhr.responseText);
                        if (res.status === 'success' && res.click_id) {
                            self.clickId = res.click_id;
                            self.offerUrl = res.offer_url;
                            try { sessionStorage.setItem(self.config.storageKey, res.click_id); } catch (e) {}
                            if (self.config.autoBindCta) {
                                self.updateCtaLinks();
                            }
                            if (typeof self.config.onSuccess === 'function') {
                                self.config.onSuccess(res);
                            }
                        }
                    } catch (e) {}
                }
            };
            xhr.send(JSON.stringify(payload));
        },

        updateCtaLinks: function () {
            if (!this.clickId) return;
            var links = document.querySelectorAll('a.edgecash-cta, a[data-edgecash-cta], a[href*="{click_id}"], a.cta-btn, .btn-cta');
            for (var i = 0; i < links.length; i++) {
                var a = links[i];
                if (this.offerUrl) {
                    a.href = this.offerUrl;
                } else {
                    var currentHref = a.getAttribute('href') || '';
                    if (currentHref.indexOf('{click_id}') !== -1) {
                        a.href = currentHref.replace(/{click_id}/g, encodeURIComponent(this.clickId));
                    } else if (currentHref && currentHref !== '#' && currentHref.indexOf('javascript:') !== 0) {
                        var sep = currentHref.indexOf('?') === -1 ? '?' : '&';
                        a.href = currentHref + sep + 'click_id=' + encodeURIComponent(this.clickId);
                    }
                }
            }
        },

        // Conversion tracking helper (client-side pixel / postback)
        conversion: function (data) {
            data = data || {};
            var clickId = data.click_id || this.clickId || sessionStorage.getItem(this.config.storageKey);
            if (!clickId) {
                console.warn('[EdgeCash] No click_id available for conversion.');
                return;
            }
            var endpoint = (this.config.trackerUrl || '') + '/postback/';
            var params = [
                'click_id=' + encodeURIComponent(clickId),
                'payout=' + encodeURIComponent(data.payout || 0),
                'goal=' + encodeURIComponent(data.goal || data.goal_id || 'default'),
                'transaction_id=' + encodeURIComponent(data.transaction_id || data.txid || '')
            ];
            var img = new Image(1, 1);
            img.src = endpoint + '?' + params.join('&');
        }
    };

    window.EdgeCash = EdgeCash;

    // Auto-init on DOMContentLoaded
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { EdgeCash.init(); });
    } else {
        EdgeCash.init();
    }
})(window, document);
