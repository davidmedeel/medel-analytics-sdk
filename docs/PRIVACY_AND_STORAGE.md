# Privacy, Non-Repeating Visitors & Storage Architecture

## 1. Zero-Cookie Non-Repeating Visitor Identity
In `privacy_first` mode:
1. Each calendar day generates a random 128-bit salt stored in SQLite `meta` (`salt_YYYY-MM-DD`).
2. A visitor's anonymous identifier is derived using HMAC-SHA256:
   `hash_hmac('sha256', "$ip|$userAgent|$siteHost|$day|$dailySalt", $secretSalt)`
3. **Zero PII Stored:** Raw IPs and raw User-Agent strings are never written to SQLite.
4. **Zero Duplicate Unique Visitors:** Table `visitors_daily` enforces `PRIMARY KEY (day, visitor_hash)` with `INSERT OR IGNORE`, guaranteeing concurrent page loads or reloads by the same person never increment unique visitors twice on the same day.
5. **GDPR / AEPD Friendly:** Because no persistent tracking cookies or cross-day identifiers are stored in the visitor's browser, cookie consent banners are not required for basic first-party telemetry under standard EU ePrivacy rules.

---

## 2. GA4-Style Engaged Sessions & Bounce Rate
A session is grouped over a sliding 30-minute window (`session_ttl_minutes`). A session starts with `is_engaged = 0` and automatically transitions to `is_engaged = 1` when ANY of these occur:
- The visitor views **2 or more pages**, OR
- Active tab engagement reaches **10+ seconds** via heartbeat, OR
- A **conversion event** occurs during the session.

`Bounce Rate` is accurately reported as `100% - Engagement Rate`.

---

## 3. Compact SQLite Storage & Automatic Roll-Ups
Rather than letting raw `pageviews` and `events` grow indefinitely:
1. Normalized short tokens (`Chrome`, `iOS`, `mobile`) keep raw rows tiny (~150–250 bytes).
2. Any day strictly older than `retention_days` is summarized once into 5 compact historical tables:
   - `daily_overview`
   - `daily_pages`
   - `daily_sources`
   - `daily_geo_tech`
   - `daily_events`
3. Expired raw rows and old daily salts (`> 7 days`) are pruned inside a single atomic transaction, followed by `PRAGMA incremental_vacuum(500)`.
4. Queries transparently merge recent raw rows and rolled-up daily rows with zero overlap, keeping multi-year history intact inside a single portable file.
