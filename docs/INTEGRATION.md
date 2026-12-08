# Integration Guide

## 1. Requirements
- PHP **8.1+**
- Extensions: `pdo_sqlite`, `json`, `curl` (optional)
- Writable directory for `db_path` (SQLite also creates `-wal` and `-shm` sidecar files in the same directory).

---

## 2. Tracking Modes

### Server-Side Tracking (Zero JS Needed)
You can track requests directly in PHP middleware:
```php
$analytics->trackPageView([
    'url'   => $_SERVER['REQUEST_URI'],
    'title' => $pageTitle ?? '',
]);
```

### Browser Beacon + Server Endpoint (Recommended)
Using `assets/medel-analytics.js` gives you:
- Automatic SPA (`pushState` / `popstate`) navigation tracking.
- Active **Engagement Time** tracking (pauses when tab is hidden via `visibilitychange`).
- **Scroll Depth** percentage (`0–100%`) sent on `pagehide` / tab switch for accurate GA4-style Engaged Sessions and Bounce Rate.
- Screen resolution telemetry (`screen`).

Important: Avoid calling BOTH server-side `trackPageView()` and browser `medel-analytics.js` on the same page load unless you want JS heartbeats only—if you rely on the JS beacon, let `medel-analytics.js` handle `pageview` + `heartbeat` + client `event` calls, and call `$analytics->trackEvent('purchase', ...)` from your payment confirmation hook with `'dedupe_key' => 'order:' . $orderId`.

---

## 3. Reverse Proxies & Cloudflare Country Detection
`Medel Analytics SDK` reads standard proxy headers automatically:
- Client IP: `CF-Connecting-IP`, `X-Forwarded-For`, `X-Real-IP`, `REMOTE_ADDR`
- Country (ISO alpha-2): `CF-IPCountry`, `X-Country-Code`, `X-AppEngine-Country`, with `Accept-Language` region fallback (e.g., `en-US` → `US`).

---

## 4. Recommended Scheduled Maintenance (Cron / CLI)
By default, `auto_rollup_probability` (`2%`) automatically triggers maintenance in the background on ~2% of tracked pageviews. For high-traffic sites, set `'auto_rollup_probability' => 0` and run a daily cron instead:

```php
<?php
// cron_analytics_maintenance.php
require_once __DIR__ . '/autoload.php';

$analytics = new \Medel\Analytics\MedelAnalytics([...]);
$result = $analytics->runMaintenance();
echo json_encode($result) . PHP_EOL;
```
