# Medel Analytics SDK

**Zero-dependency, privacy-first, headless web analytics SDK for PHP 8.1+ powered by SQLite WAL, automatic daily roll-ups, AI traffic attribution (`ChatGPT`, `Perplexity`, `Claude`, `Gemini`), and GA4-grade e-commerce funnels.**

Designed for developers and platforms that want full ownership of their analytics data without cookies, GDPR consent banners, heavy external scripts, or MySQL configuration. **You own the engine and raw JSON API; plug in any dashboard UI you want.**

---

## Why Medel Analytics SDK?

| Capability | Medel Analytics SDK | Google Analytics 4 |
| :--- | :--- | :--- |
| **Setup** | 1 PHP require + single `.sqlite` file | External cloud property + tag setup |
| **Cookies / GDPR Banner** | Optional (`privacy_first` default = **zero cookies**) | Cookie-based tracking |
| **AI Search Attribution** | First-class (`ChatGPT`, `Perplexity`, `Claude`, `Gemini`, `Copilot`, AI crawlers) | Grouped or partial |
| **Duplicate Visitor Protection** | Daily `(day, visitor_hash)` uniqueness + rapid double-fire dedupe | Heuristic client ID |
| **Storage Efficiency** | Auto daily roll-ups + raw row pruning + `PRAGMA incremental_vacuum` | Cloud-managed |
| **E-commerce Funnel & Dedupe** | Built-in (`view_item` → `add_to_cart` → `begin_checkout` → `purchase` w/ `dedupe_key`) | Event setup required |
| **UI Lock-in** | **Headless JSON / CSV API** — build your own chart UI | Fixed GA4 UI |

---

## Key Features

- **Zero External Dependencies:** Runs purely on PHP `>= 8.1` with `pdo_sqlite` and `json` (works via Composer PSR-4 or standalone `autoload.php`).
- **True Non-Repeating Visitors:** Privacy-first daily rotating HMAC (`SHA-256(IP | UA | Host | Day | RotatingDailySalt)`) with `PRIMARY KEY (day, visitor_hash)` and sliding 30-minute session grouping. Never stores raw IPs or PII.
- **First-Class AI & Search Attribution:** Automatically detects referrals and UTMs from **ChatGPT** (`chatgpt.com`, `utm_source=chatgpt.com`), **Perplexity**, **Claude**, **Gemini**, **Copilot**, **Google**, **Bing**, **Pinterest**, **TikTok**, **Instagram**, and more.
- **Separate AI Crawler Telemetry:** Filters out bots (`Googlebot`, `Bingbot`, `GPTBot`, `OAI-SearchBot`, `ChatGPT-User`, `PerplexityBot`, `ClaudeBot`) from human visitor metrics while recording AI crawler hits separately.
- **Compact Storage Forever:** Raw granular visits auto-aggregate into `daily_*` summary tables after `retention_days` (default: `90`), delete expired raw rows, and reclaim SQLite pages cleanly—keeping multi-year history in a few megabytes.
- **GA4+ Reporting Engine:** Single-call `getFullDashboard($from, $to)` with Real-Time (5 min), Period-over-Period `%` deltas, Hourly/Daily series, Engagement Rate, Bounce Rate, Funnel drop-offs, Country/Device/Browser/OS breakdowns, and CSV export.

---

## Installation

### Option A: Composer
```bash
composer require medel/analytics-sdk
```

### Option B: Standalone (No Composer Required)
Clone or copy the repository into your project and include `autoload.php`:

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
]);
```

### 2. Expose the Beacon Endpoint (`/api/analytics.php`)
```php
<?php
require_once __DIR__ . '/vendor/autoload.php';

$analytics = new \Medel\Analytics\MedelAnalytics([...]);
$analytics->handleHttpBeacon();
```

### 3. Add the Tiny JS Tracker (`< 3.5 KB`) to Your Footer
```html
<script defer src="/assets/medel-analytics.js" data-endpoint="/api/analytics.php"></script>
```

### 4. Track E-Commerce / Conversion Events (JS or PHP)
**Client-side (JavaScript):**
```html
<script>
// Track add to cart
MedelAnalytics.track('add_to_cart', {
  value: 14.99,
  currency: 'USD',
  metadata: { product_id: 'sku-101' }
});
</script>
```

**Server-side (PHP Webhook / Order Confirmation with `dedupe_key`):**
```php
$analytics->trackEvent('purchase', [
    'is_conversion' => true,
    'value'         => 29.98,
    'currency'      => 'USD',
    'dedupe_key'    => 'order:' . $orderNumber,
    'server_side'   => true,
    'metadata'      => ['gateway' => 'stripe'],
]);
```

### 5. Query Data for Your Own Custom Dashboard UI
```php
$from = date('Y-m-d', strtotime('-29 days'));
$to   = date('Y-m-d');

$data = $analytics->getFullDashboard($from, $to);

header('Content-Type: application/json');
echo json_encode($data, JSON_PRETTY_PRINT);
```

---

## Documentation

- [Integration Guide](docs/INTEGRATION.md) — PHP/Apache/Nginx/Cloudflare setup and e-commerce funnel instrumentation.
- [API Reference](docs/API_REFERENCE.md) — Full list of methods, configuration options, and JSON schemas.
- [Privacy, Bot Filtering & Storage Roll-Ups](docs/PRIVACY_AND_STORAGE.md) — How non-repeating visitors, GDPR privacy, and SQLite compaction work under the hood.

---

## Running Tests

Requires PHP 8.1+ with `pdo_sqlite`:

```bash
php tests/run.php
```

---

## License

MIT License — Built by [David Medel (Medel Platforms)](https://medel.es).
