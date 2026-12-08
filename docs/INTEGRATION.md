# Integration Guide

## 1. Requirements & Architecture Scope
- PHP **8.1+** with `pdo_sqlite` and `json`
- Single-server deployment (VPS or dedicated server with local SSD/filesystem for SQLite WAL). Multi-node load-balanced setups require a shared database rather than a local SQLite file.
- Writable directory for `db_path` (SQLite writes `-wal`, `-shm`, and `.maintenance.lock` alongside the `.sqlite` file).

---

## 2. Capturing AI Crawlers (`GPTBot`, `ClaudeBot`, `PerplexityBot`)
AI crawlers parse HTML directly and almost never execute JavaScript. Call `trackServerBotIfApplicable()` in your public PHP entry point or header:

```php
$analytics->trackServerBotIfApplicable();
```

How it stays fast:
- SQLite initialization inside `MedelAnalytics` is **lazy**.
- For normal human visitors, `trackServerBotIfApplicable()` inspects `$_SERVER['HTTP_USER_AGENT']` in memory (<0.1ms) and returns `null` without opening SQLite.
- When an AI crawler hits your HTML, it increments `daily_ai_crawlers` (storing bot name + `last_path`) without polluting human visitor KPIs.

---

## 3. Geolocation Without External GeoIP Databases
To avoid bundling heavy MaxMind `.mmdb` databases, `UserAgentParser::resolveCountry()` checks standard edge/proxy headers in order:
1. `HTTP_CF_IPCOUNTRY` (Cloudflare — enabled automatically when proxying through Cloudflare)
2. `HTTP_X_COUNTRY_CODE`
3. `HTTP_X_APPENGINE_COUNTRY`
4. `GEOIP_COUNTRY_CODE` (Nginx/Apache GeoIP2 module)
5. Fallback to browser `HTTP_ACCEPT_LANGUAGE` region subtag (e.g., `en-US` → `US`)

> **Important:** On a bare PHP server *without* Cloudflare or Nginx/Apache GeoIP headers, visitors whose browser only sends `en` (without `-US` / `-GB`) resolve to `UN` (`Unknown`). Report field `geo_tech.geo_header_detected` lets dashboards warn users when GeoIP headers are not present.

---

## 4. Stripe / PayPal Webhook Conversion Attribution
Webhooks originate from Stripe/PayPal servers (`54.x.x.x`), not the customer's browser. To prevent conversions from being misattributed to `Direct` or detached from the original funnel session (`view_item → add_to_cart → begin_checkout → purchase`):

1. When creating the payment session on your checkout API:
```php
$ctx = $analytics->getAttributionContext();
// Pass $ctx fields into Stripe Checkout `metadata` or your DB pending order record
```
2. Inside your webhook handler / order finalizer:
```php
$analytics->trackEvent('purchase', [
    'is_conversion' => true,
    'value'         => $orderTotal,
    'currency'      => 'USD',
    'dedupe_key'    => 'order:' . $orderNumber,
    'server_side'   => true,
    'visitor_hash'  => $ctx['visitor_hash'],
    'session_id'    => $ctx['session_id'],
    'source'        => $ctx['source'],
    'channel'       => $ctx['channel'],
]);
```

---

## 5. High-Traffic SQLite Concurrency & Scheduled Cron
In `handleHttpBeacon()`, the SDK sends the JSON response and closes the HTTP connection via `fastcgi_finish_request()` before running probabilistic maintenance, and `runMaintenance()` uses an exclusive non-blocking file lock (`flock(..., LOCK_EX | LOCK_NB)`) to avoid `SQLITE_BUSY`.

For very high-traffic sites, disable inline maintenance (`'auto_rollup_probability' => 0`) and run a daily cron:
```php
<?php
require_once __DIR__ . '/autoload.php';
$analytics = new \Medel\Analytics\MedelAnalytics([...]);
echo json_encode($analytics->runMaintenance()) . PHP_EOL;
```
