# API Reference

## Configuration Options (`Medel\Analytics\Config`)

| Option | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `db_path` | `string` | `/tmp/medel_analytics.sqlite` | Path to SQLite database file |
| `secret_salt` | `string` | `'change-this-default-secret-salt'` | Secret HMAC key (keep private!) |
| `site_host` | `string` | `$_SERVER['HTTP_HOST']` | Canonical host used to ignore internal referrers |
| `timezone` | `string` | `'UTC'` | IANA timezone for daily boundaries & hourly charts |
| `retention_days` | `int` | `90` | Days before raw rows roll up into compact daily summaries |
| `session_ttl_minutes` | `int` | `30` | Sliding window for grouping consecutive hits into one session |
| `tracking_mode` | `string` | `'privacy_first'` | `'privacy_first'` (zero cookies) or `'cookie'` (`_medel_vid` multi-day cookie) |
| `cookie_ttl_days` | `int` | `90` | Expiration days for `_medel_vid` when `tracking_mode === 'cookie'` |
| `dedupe_seconds` | `int` | `2` | Ignores accidental rapid duplicate pageviews on same path |
| `auto_rollup_probability` | `int` | `2` | `%` chance (0–100) to trigger post-response maintenance |
| `respect_dnt` | `bool` | `false` | Honor browser `DNT: 1` header |
| `ignore_bots` | `bool` | `true` | Exclude crawlers/bots from human KPIs |
| `excluded_ips` | `string[]` | `[]` | List of admin/office IPs to ignore |
| `excluded_path_prefixes` | `string[]` | `['/admin', '/api']` | URL prefixes ignored by tracking methods |

---

## Ingestion & Context Methods (`MedelAnalytics`)

- `trackServerBotIfApplicable(?array $server = null): ?string` — Zero-SQLite check for human requests; records AI crawler hits (`GPTBot`, `OAI-SearchBot`, `PerplexityBot`, `ClaudeBot`, etc.) + path directly in PHP.
- `getAttributionContext(?array $server = null, ?array $cookies = null): array` — Returns `visitor_hash`, active `session_id`, `source`, and `channel` for checkout / Stripe / PayPal metadata propagation.
- `trackPageView(array $payload = [], ?array $server = null, ?array $cookies = null, bool $runMaintenanceNow = true): array`
- `trackHeartbeat(array $payload = [], ?array $server = null, ?array $cookies = null): bool`
- `trackEvent(string $eventName, array $params = [], ?array $server = null, ?array $cookies = null): array`
- `handleHttpBeacon(): void` — Parses POST JSON / `sendBeacon`, responds immediately, closes client socket via `fastcgi_finish_request()`, and triggers probabilistic maintenance asynchronously.

---

## Query Methods (`$analytics->reports()` or `$analytics->getFullDashboard()`)

- `getFullDashboard(string $fromDay, string $toDay): array` — Returns `realtime`, `overview`, `acquisition`, `pages`, `geo_tech`, `events_funnel`, and `storage`.
- `getRealtime(int $minutes = 5): array` — Active visitors, active sessions, pageviews, top active pages/sources, and latest event stream.
- `getOverview(string $fromDay, string $toDay): array` — Current KPIs, equal-length previous-period KPIs, percentage `deltas`, and hourly (`$from === $to`) or daily time-series.
- `getChannelsAndSources(string $fromDay, string $toDay, int $limit = 25): array` — Channels (`AI Search`, `Organic Search`, `Organic Social`, `Direct`, etc.), sources (`ChatGPT`, `Perplexity`, `Google`, `Bing`, `Pinterest`), conversion rates, revenue, and `ai_crawlers` (including `last_path`).
- `getTopPages(string $fromDay, string $toDay, int $limit = 25): array` — `views`, `uniques`, `entries`, `exits`.
- `getGeographyAndTech(string $fromDay, string $toDay, int $limit = 15): array` — `countries`, `geo_header_detected`, `devices`, `browsers`, `operating_systems`.
- `getEventsAndFunnel(string $fromDay, string $toDay): array` — Top events + built-in 5-step e-commerce conversion funnel (`sessions` → `view_item` → `add_to_cart` → `begin_checkout` → `purchase`).
- `exportCsv(string $dataset, string $fromDay, string $toDay): string` — Exports `overview`, `sources`, `pages`, or `events`.

---

## Storage & Maintenance

- `getStorageStats(): array` — Database + WAL size, raw row counts, rolled-up days, and `last_maintenance_at`.
- `runMaintenance(?int $overrideRetentionDays = null): array` — Acquires non-blocking `flock(..., LOCK_EX | LOCK_NB)`, rolls up expired raw days into `daily_*` summary tables, deletes expired raw rows + old daily salts, and executes `PRAGMA incremental_vacuum(500)`.
