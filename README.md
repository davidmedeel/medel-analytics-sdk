<div align="center">

# 📊 medel/analytics-sdk

**Zero-dependency, privacy-first, headless web analytics SDK for PHP 8.1+.**

SQLite WAL storage, automatic daily roll-ups, AI traffic & crawler attribution (`ChatGPT`, `Perplexity`, `Claude`, `Gemini`), and GA4-grade e-commerce funnels — zero cookies, zero external scripts.

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4.svg)](https://www.php.net/)
[![Storage](https://img.shields.io/badge/Storage-SQLite%20WAL-003B57.svg)](#)
[![Zero Dependencies](https://img.shields.io/badge/Dependencies-0-10b981.svg)](#)

</div>

---

Designed for developers and platforms that want full ownership of their analytics data without cookies, GDPR consent banners, heavy external scripts, or MySQL configuration. **You own the engine and raw JSON API; plug in any dashboard UI you want.**

---

## Scope & Honest Comparison vs. Google Analytics 4

| Capability | Medel Analytics SDK | Google Analytics 4 |
| :--- | :--- | :--- |
| **Setup** | 1 PHP require + single `.sqlite` file | External cloud property + tag setup |
| **Cookies / GDPR Banner** | `privacy_first` default = **zero cookies** (no banner needed) | Cookie-based tracking |
| **Multi-Day / Cross-Session Retention** | Optional (`tracking_mode => 'cookie'` enables multi-day tracking with consent) | Built-in |
| **AI Search & Crawler Telemetry** | First-class (`ChatGPT`, `Perplexity`, `Claude`, `Gemini` + PHP AI crawler hook) | Grouped or invisible for non-JS bots |
| **Webhook Conversion Attribution** | Exact (`getAttributionContext()` → Stripe/PayPal metadata → `trackEvent()`) | Measurement Protocol required |
| **Paid Ads & Search Console** | Not connected (use alongside GA4 if running Google Ads campaigns) | Native Google Ads & GSC |
| **Scaling Architecture** | Ideal for single VPS / dedicated server (SQLite WAL + `flock`) | Multi-region cloud |
| **UI Lock-in** | **Headless JSON / CSV API** — build your own chart UI | Fixed GA4 UI |

> **Rule of thumb:** Use **Medel Analytics SDK** as your lightweight, privacy-first, 100%-owned source of truth on single-node VPS/dedicated PHP apps. If you run heavy **Google Ads paid campaigns** or run **multiple load-balanced PHP servers**, pair it with GA4 or a shared database adapter.

---

## Key Features

- **Zero External Dependencies:** Runs purely on PHP `>= 8.1` with `pdo_sqlite` and `json` (works via Composer PSR-4 or standalone `autoload.php`).
- **Two Privacy Modes (`privacy_first` & `cookie`):**
  - `privacy_first` *(default)*: Daily rotating HMAC (`SHA-256(IP | UA | Host | Day | DailySalt)`) with `PRIMARY KEY (day, visitor_hash)` — **non-repeating daily visitors, zero cookies, zero stored IPs**.
  - `cookie` *(optional)*: Issues a first-party HttpOnly cookie (`_medel_vid`) for cross-day user retention and multi-day attribution *(requires cookie consent banner in EU/GDPR jurisdictions)*.
- **Server-Side AI Bot Detection (`trackServerBotIfApplicable()`):** Bots like `GPTBot`, `OAI-SearchBot`, `ClaudeBot`, and `PerplexityBot` rarely execute JavaScript. Calling `trackServerBotIfApplicable()` in PHP checks only the `User-Agent` header in memory (<0.1ms), **never opens SQLite for human visitors**, and records AI crawler hits + paths separately.
- **Webhook Conversion Attribution (`getAttributionContext()`):** Capture `visitor_hash`, `session_id`, `source`, and `channel` before redirecting to Stripe/PayPal, store them in gateway metadata, and re-inject them when the webhook confirms payment.
- **Concurrency-Safe Roll-Ups & Vacuum:** `handleHttpBeacon()` sends the JSON response and closes the HTTP connection via `fastcgi_finish_request()` *before* running probabilistic maintenance, while `runMaintenance()` uses a non-blocking exclusive file lock (`flock`) so traffic spikes never trigger `SQLITE_BUSY`.

---

## Installation

### Option A: Composer
```bash
composer require medel/analytics-sdk
```

### Option B: Standalone (No Composer Required)
```php
require_once __DIR__ . '/medel-analytics-sdk/autoload.php';
```

---

## Quick Start

### 1. Initialize the SDK
```php
<?php

use Medel\Analytics\MedelAnalytics;

$analytics = new MedelAnalytics([
    'db_path'        => __DIR__ . '/storage/analytics.sqlite',
    'secret_salt'    => 'replace-with-a-long-random-secret-key',
    'site_host'      => 'example.com',
    'timezone'       => 'Europe/Madrid',
    'retention_days' => 90,
    'tracking_mode'  => 'privacy_first', // or 'cookie' (requires consent banner in EU)
]);
```

### 2. Capture Non-JS AI Crawlers in PHP (Zero Cost for Humans)
Add this line at the top of your public page header/middleware:
```php
$analytics->trackServerBotIfApplicable();
```

### 3. Expose the Beacon Endpoint (`/api/analytics.php`)
```php
<?php
require_once __DIR__ . '/vendor/autoload.php';

$analytics = new \Medel\Analytics\MedelAnalytics([...]);
$analytics->handleHttpBeacon();
```

### 4. Add the Tiny JS Tracker (`< 3.5 KB`) to Your Footer
```html
<script defer src="/assets/medel-analytics.js" data-endpoint="/api/analytics.php"></script>
```

### 5. Preserve Attribution Across Payment Webhooks
```php
// 1. Before redirecting customer to Stripe / PayPal:
$ctx = $analytics->getAttributionContext();
// Save $ctx['visitor_hash'], $ctx['session_id'], $ctx['source'], $ctx['channel'] in Stripe metadata or session

// 2. Inside your Stripe / PayPal webhook (or return handler):
$analytics->trackEvent('purchase', [
    'is_conversion' => true,
    'value'         => 29.98,
    'currency'      => 'USD',
    'dedupe_key'    => 'order:' . $orderNumber,
    'server_side'   => true,
    'visitor_hash'  => $meta['analytics_visitor_hash'] ?? null,
    'session_id'    => $meta['analytics_session_id'] ?? null,
    'source'        => $meta['analytics_source'] ?? 'Direct',
    'channel'       => $meta['analytics_channel'] ?? 'Direct',
]);
```

---

## Documentation

- [Integration Guide](docs/INTEGRATION.md) — AI crawler hook, payment webhook attribution, GeoIP header setup (`CF-IPCountry` / `GEOIP_COUNTRY_CODE`), and cron maintenance.
- [API Reference](docs/API_REFERENCE.md) — Full list of methods, configuration options, and JSON schemas.
- [Privacy, Non-Repeating Visitors & Storage](docs/PRIVACY_AND_STORAGE.md) — `privacy_first` vs `cookie` GDPR rules, `flock` concurrency locking, and SQLite roll-ups.

---

## Running Tests

```bash
php tests/run.php
```

---

## License

## 📄 License

MIT License — Built by [David Medel](https://davidmedel.es) ([Medel Platforms](https://medel.es)).
