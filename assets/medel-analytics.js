/**
 * Medel Analytics SDK Browser Tracker (Privacy-First, Zero Cookies)
 * Tracks pageviews, SPA navigations, active engagement time, scroll depth, and custom events.
 */
(function (w, d) {
    'use strict';

    var scriptEl = d.currentScript;
    var endpoint = (w.MEDEL_ANALYTICS_ENDPOINT) ||
        (scriptEl && scriptEl.getAttribute('data-endpoint')) ||
        '/api/analytics';

    var activeMs = 0;
    var lastTick = Date.now();
    var isVisible = d.visibilityState !== 'hidden';
    var maxScroll = 0;
    var heartbeatSent = false;

    function send(payload) {
        try {
            var body = JSON.stringify(payload);
            if (navigator.sendBeacon) {
                var blob = new Blob([body], { type: 'application/json' });
                if (navigator.sendBeacon(endpoint, blob)) return;
            }
            if (w.fetch) {
                w.fetch(endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: body,
                    keepalive: true
                }).catch(function () {});
            }
        } catch (_) {}
    }

    function computeScroll() {
        var docEl = d.documentElement;
        var scrollTop = w.pageYOffset || docEl.scrollTop || 0;
        var totalH = Math.max(docEl.scrollHeight - w.innerHeight, 1);
        var pct = Math.min(100, Math.max(0, Math.round((scrollTop / totalH) * 100)));
        if (pct > maxScroll) maxScroll = pct;
    }

    function flushTime() {
        var now = Date.now();
        if (isVisible) {
            activeMs += Math.max(0, now - lastTick);
        }
        lastTick = now;
    }

    function sendHeartbeat() {
        flushTime();
        var sec = Math.round(activeMs / 1000);
        if (sec < 1 && maxScroll < 10) return;
        activeMs = 0;
        heartbeatSent = true;
        send({
            type: 'heartbeat',
            engaged_seconds: sec,
            scroll_depth: maxScroll
        });
    }

    function trackPageView(customUrl) {
        heartbeatSent = false;
        activeMs = 0;
        lastTick = Date.now();
        maxScroll = 0;
        send({
            type: 'pageview',
            url: customUrl || w.location.href,
            title: d.title || '',
            referrer: d.referrer || '',
            screen: (w.screen && w.screen.width && w.screen.height) ? (w.screen.width + 'x' + w.screen.height) : ''
        });
    }

    function trackEvent(name, params) {
        if (!name) return;
        var data = params && typeof params === 'object' ? params : {};
        send({
            type: 'event',
            name: String(name),
            url: data.url || w.location.href,
            value: data.value || 0,
            currency: data.currency || 'USD',
            is_conversion: !!data.is_conversion,
            dedupe_key: data.dedupe_key || '',
            metadata: data.metadata || {}
        });
    }

    d.addEventListener('visibilitychange', function () {
        flushTime();
        isVisible = d.visibilityState !== 'hidden';
        if (!isVisible) {
            sendHeartbeat();
        }
    });

    w.addEventListener('scroll', computeScroll, { passive: true });
    w.addEventListener('pagehide', function () {
        if (!heartbeatSent || activeMs > 1000) {
            sendHeartbeat();
        }
    });

    // Optional SPA navigation tracking
    if (w.history && w.history.pushState) {
        var origPush = w.history.pushState;
        w.history.pushState = function () {
            sendHeartbeat();
            origPush.apply(this, arguments);
            setTimeout(function () { trackPageView(w.location.href); }, 50);
        };
        w.addEventListener('popstate', function () {
            sendHeartbeat();
            setTimeout(function () { trackPageView(w.location.href); }, 50);
        });
    }

    w.MedelAnalytics = {
        track: trackEvent,
        pageView: trackPageView,
        flush: sendHeartbeat
    };

    if (!(scriptEl && scriptEl.hasAttribute('data-manual'))) {
        if (d.readyState === 'loading') {
            d.addEventListener('DOMContentLoaded', function () { trackPageView(); });
        } else {
            trackPageView();
        }
    }
})(window, document);
