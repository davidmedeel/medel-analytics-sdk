# Privacy, Non-Repeating Visitors & Storage Architecture

## 1. `privacy_first` vs. `cookie` Mode (GDPR & Retention Trade-off)

### Default: `privacy_first` (Zero Cookies, GDPR Banner-Free)
1. Each calendar day generates a random 128-bit salt stored in SQLite `meta` (`salt_YYYY-MM-DD`).
2. Anonymous visitor identity is derived via HMAC-SHA256:
   `hash_hmac('sha256', "$ip|$userAgent|$siteHost|$day|$dailySalt", $secretSalt)`
3. **Zero PII Stored:** Raw IPs and full User-Agent strings are never persisted to SQLite.
4. **Zero Duplicate Daily Visitors:** `visitors_daily` enforces `PRIMARY KEY (day, visitor_hash)` with `INSERT OR IGNORE`.
5. **Known Trade-off:** Because the salt rotates every 24 hours, a visitor returning 5 days later counts as a new daily unique visitor—you get accurate daily unique counts without cookies, but not cross-day cohorts or long-term LTV.

### Optional: `cookie` Mode (`tracking_mode => 'cookie'`)
- Issues an opaque first-party HttpOnly cookie (`_medel_vid`, `SameSite=Lax`) valid for `cookie_ttl_days` (default `90`).
- Preserves the same `visitor_hash` across days for multi-day attribution and repeat visitor tracking.
- **GDPR / EU Note:** Issuing a persistent analytics cookie triggers cookie consent banner requirements under EU ePrivacy / AEPD regulations.

---

## 2. GA4-Style Engaged Sessions & Bounce Rate
A session is grouped over a sliding 30-minute window (`session_ttl_minutes`). A session starts with `is_engaged = 0` and flips to `is_engaged = 1` when ANY of these occur:
- **2+ pageviews**, OR
- **10+ seconds** of active tab engagement via heartbeat, OR
- Any **conversion event** (`is_conversion = true`).

`Bounce Rate` is reported as `100% - Engagement Rate`.

---

## 3. Concurrency-Safe SQLite Roll-Ups & Vacuum
Although SQLite WAL allows concurrent reads alongside writes, only **one writer** executes at a time. To keep `runMaintenance()` safe under traffic spikes:
1. `handleHttpBeacon()` flushes JSON and finishes the client request via `fastcgi_finish_request()` before triggering maintenance.
2. `runMaintenance()` acquires an exclusive non-blocking file lock (`flock($fp, LOCK_EX | LOCK_NB)`) on `<db_path>.maintenance.lock`. If another process is already rolling up data, concurrent calls return immediately (`skipped_locked: true`) without triggering `SQLITE_BUSY`.
3. Any day strictly older than `retention_days` is summarized atomically into `daily_overview`, `daily_pages`, `daily_sources`, `daily_geo_tech`, and `daily_events`, expired raw rows are deleted, and `PRAGMA incremental_vacuum(500)` reclaims freed pages.
