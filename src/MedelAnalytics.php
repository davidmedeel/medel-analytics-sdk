<?php

declare(strict_types=1);

namespace Medel\Analytics;

use Medel\Analytics\Storage\SqliteStorage;
use PDO;

/**
 * Medel Analytics SDK — Privacy-first, zero-dependency headless analytics engine.
 */
final class MedelAnalytics
{
    public const VERSION = '1.0.0';

    private Config $config;
    private SqliteStorage $storage;
    private ReportEngine $reports;

    public function __construct(array|Config $config = [])
    {
        $this->config = $config instanceof Config ? $config : new Config($config);
        $this->storage = new SqliteStorage($this->config);
        $this->reports = new ReportEngine($this->config, $this->storage);
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function reports(): ReportEngine
    {
        return $this->reports;
    }

    /**
     * Records a page view with bot filtering, rapid double-fire deduplication,
     * unique daily visitor enforcement, and GA4-style session grouping.
     */
    public function trackPageView(array $payload = [], ?array $server = null, ?array $cookies = null): array
    {
        $srv = $server ?? $_SERVER;
        $cks = $cookies ?? $_COOKIE;
        $now = isset($payload['timestamp']) ? (int)$payload['timestamp'] : time();

        $tz = new \DateTimeZone($this->config->timezone);
        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
        $day = $dt->format('Y-m-d');
        $hourUtc = (int)(new \DateTimeImmutable('@' . $now))->format('G');

        $userAgent = (string)($payload['user_agent'] ?? ($srv['HTTP_USER_AGENT'] ?? ''));
        $ip = (string)($payload['ip'] ?? PrivacyIdentity::resolveClientIp($srv));

        if ($this->config->respectDnt && (string)($srv['HTTP_DNT'] ?? '') === '1') {
            return ['tracked' => false, 'reason' => 'dnt'];
        }

        if (in_array($ip, $this->config->excludedIps, true)) {
            return ['tracked' => false, 'reason' => 'excluded_ip'];
        }

        if ($this->config->ignoreBots && BotDetector::isBot($userAgent)) {
            $aiBot = BotDetector::detectAiCrawler($userAgent);
            if ($aiBot !== null) {
                $this->storage->recordAiCrawler($day, $aiBot);
            }
            return ['tracked' => false, 'reason' => 'bot', 'ai_crawler' => $aiBot];
        }

        $rawUrl = (string)($payload['url'] ?? ($srv['REQUEST_URI'] ?? '/'));
        $path = $this->normalizePath($rawUrl);

        foreach ($this->config->excludedPathPrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                return ['tracked' => false, 'reason' => 'excluded_path'];
            }
        }

        $dailySalt = $this->storage->getDailySalt($day);
        $visitorHash = (string)($payload['visitor_hash'] ?? PrivacyIdentity::resolveVisitorHash(
            $this->config,
            $ip,
            $userAgent,
            $day,
            $dailySalt,
            $cks
        ));

        $pdo = $this->storage->pdo();

        // Deduplicate rapid accidental double-fires on the exact same page
        if ($this->config->dedupeSeconds > 0) {
            $dupStmt = $pdo->prepare(
                'SELECT id, session_id FROM pageviews
                 WHERE visitor_hash = ? AND path = ? AND created_ts >= ?
                 ORDER BY id DESC LIMIT 1'
            );
            $dupStmt->execute([$visitorHash, $path, $now - $this->config->dedupeSeconds]);
            if ($dup = $dupStmt->fetch()) {
                return [
                    'tracked' => false,
                    'reason' => 'deduplicated',
                    'visitor_hash' => $visitorHash,
                    'session_id' => (int)$dup['session_id'],
                ];
            }
        }

        $referrer = (string)($payload['referrer'] ?? ($srv['HTTP_REFERER'] ?? ''));
        $attribution = Attribution::classify($rawUrl, $referrer, $this->config->siteHost);
        $uaParsed = UserAgentParser::parse($userAgent);
        $country = (string)($payload['country'] ?? UserAgentParser::resolveCountry($srv));
        $screenRes = substr(trim((string)($payload['screen'] ?? '')), 0, 24);
        $pageTitle = substr(trim((string)($payload['title'] ?? '')), 0, 180);

        $pdo->beginTransaction();
        try {
            // Unique visitor daily deduplication
            $pdo->prepare(
                'INSERT OR IGNORE INTO visitors_daily (day, visitor_hash, first_seen_ts) VALUES (?, ?, ?)'
            )->execute([$day, $visitorHash, $now]);

            // Look up active session within sliding TTL window
            $ttlCutoff = $now - ($this->config->sessionTtlMinutes * 60);
            $sessStmt = $pdo->prepare(
                'SELECT id, pageviews, source, channel FROM sessions
                 WHERE visitor_hash = ? AND day = ? AND last_seen_ts >= ?
                 ORDER BY last_seen_ts DESC LIMIT 1'
            );
            $sessStmt->execute([$visitorHash, $day, $ttlCutoff]);
            $activeSession = $sessStmt->fetch();

            if ($activeSession) {
                $sessionId = (int)$activeSession['id'];
                $newPvCount = (int)$activeSession['pageviews'] + 1;
                // Preserve initial session source unless current hit brings explicit external/UTM attribution while session was Direct
                $updateSource = ($activeSession['source'] === 'Direct' && $attribution['source'] !== 'Direct');

                if ($updateSource) {
                    $pdo->prepare(
                        'UPDATE sessions
                         SET exit_path = ?, pageviews = ?, is_engaged = 1, last_seen_ts = ?,
                             source = ?, channel = ?, referrer_domain = ?, utm_campaign = ?
                         WHERE id = ?'
                    )->execute([
                        $path, $newPvCount, $now,
                        $attribution['source'], $attribution['channel'], $attribution['referrer_domain'], $attribution['utm_campaign'],
                        $sessionId,
                    ]);
                } else {
                    $pdo->prepare(
                        'UPDATE sessions SET exit_path = ?, pageviews = ?, is_engaged = 1, last_seen_ts = ? WHERE id = ?'
                    )->execute([$path, $newPvCount, $now, $sessionId]);
                }
            } else {
                $pdo->prepare(
                    'INSERT INTO sessions (
                        day, visitor_hash, source, channel, referrer_domain, utm_campaign,
                        entry_path, exit_path, country, device_type, browser, os, screen_res,
                        pageviews, is_engaged, started_ts, last_seen_ts
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, ?, ?)'
                )->execute([
                    $day, $visitorHash,
                    $attribution['source'], $attribution['channel'], $attribution['referrer_domain'], $attribution['utm_campaign'],
                    $path, $path,
                    $country, $uaParsed['device_type'], $uaParsed['browser'], $uaParsed['os'], $screenRes,
                    $now, $now,
                ]);
                $sessionId = (int)$pdo->lastInsertId();
            }

            $pdo->prepare(
                'INSERT INTO pageviews (day, hour_utc, session_id, visitor_hash, path, page_title, created_ts)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$day, $hourUtc, $sessionId, $visitorHash, $path, $pageTitle, $now]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->maybeRunProbabilisticMaintenance();

        return [
            'tracked' => true,
            'visitor_hash' => $visitorHash,
            'session_id' => $sessionId,
            'source' => $attribution['source'],
            'channel' => $attribution['channel'],
            'path' => $path,
        ];
    }

    /**
     * Updates active engagement duration and scroll depth (marks GA4-style engaged session).
     */
    public function trackHeartbeat(array $payload = [], ?array $server = null, ?array $cookies = null): bool
    {
        $srv = $server ?? $_SERVER;
        $cks = $cookies ?? $_COOKIE;
        $now = isset($payload['timestamp']) ? (int)$payload['timestamp'] : time();

        $userAgent = (string)($payload['user_agent'] ?? ($srv['HTTP_USER_AGENT'] ?? ''));
        if ($this->config->ignoreBots && BotDetector::isBot($userAgent)) {
            return false;
        }

        $tz = new \DateTimeZone($this->config->timezone);
        $day = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->format('Y-m-d');
        $ip = (string)($payload['ip'] ?? PrivacyIdentity::resolveClientIp($srv));
        $dailySalt = $this->storage->getDailySalt($day);
        $visitorHash = (string)($payload['visitor_hash'] ?? PrivacyIdentity::resolveVisitorHash(
            $this->config,
            $ip,
            $userAgent,
            $day,
            $dailySalt,
            $cks
        ));

        $addSeconds = max(0, min(1800, (int)($payload['engaged_seconds'] ?? 0)));
        $scrollDepth = max(0, min(100, (int)($payload['scroll_depth'] ?? 0)));

        $pdo = $this->storage->pdo();
        $stmt = $pdo->prepare(
            'SELECT id, engaged_seconds, max_scroll, pageviews, conversions FROM sessions
             WHERE visitor_hash = ? AND day = ?
             ORDER BY last_seen_ts DESC LIMIT 1'
        );
        $stmt->execute([$visitorHash, $day]);
        $sess = $stmt->fetch();

        if (!$sess) {
            return false;
        }

        $totalEngaged = (int)$sess['engaged_seconds'] + $addSeconds;
        $maxScroll = max((int)$sess['max_scroll'], $scrollDepth);
        $isEngaged = ($totalEngaged >= 10 || (int)$sess['pageviews'] >= 2 || (int)$sess['conversions'] >= 1) ? 1 : 0;

        $pdo->prepare(
            'UPDATE sessions
             SET engaged_seconds = ?, max_scroll = ?, is_engaged = MAX(is_engaged, ?), last_seen_ts = MAX(last_seen_ts, ?)
             WHERE id = ?'
        )->execute([$totalEngaged, $maxScroll, $isEngaged, $now, (int)$sess['id']]);

        return true;
    }

    /**
     * Tracks custom or e-commerce events (view_item, add_to_cart, begin_checkout, purchase, etc.).
     * Supports optional `dedupe_key` (e.g. `order:123`) so webhooks/reloads never double-count conversions.
     */
    public function trackEvent(string $eventName, array $params = [], ?array $server = null, ?array $cookies = null): array
    {
        $srv = $server ?? $_SERVER;
        $cks = $cookies ?? $_COOKIE;
        $now = isset($params['timestamp']) ? (int)$params['timestamp'] : time();

        $userAgent = (string)($params['user_agent'] ?? ($srv['HTTP_USER_AGENT'] ?? ''));
        $isServerWebhook = !empty($params['server_side']);
        if (!$isServerWebhook && $this->config->ignoreBots && BotDetector::isBot($userAgent)) {
            return ['tracked' => false, 'reason' => 'bot'];
        }

        $cleanName = strtolower(trim(preg_replace('/[^a-zA-Z0-9_:-]/', '_', $eventName)));
        if ($cleanName === '') {
            return ['tracked' => false, 'reason' => 'invalid_event_name'];
        }

        $tz = new \DateTimeZone($this->config->timezone);
        $day = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->format('Y-m-d');
        $ip = (string)($params['ip'] ?? PrivacyIdentity::resolveClientIp($srv));
        $dailySalt = $this->storage->getDailySalt($day);
        $visitorHash = (string)($params['visitor_hash'] ?? PrivacyIdentity::resolveVisitorHash(
            $this->config,
            $ip,
            $userAgent,
            $day,
            $dailySalt,
            $cks
        ));

        $pdo = $this->storage->pdo();
        $dedupeKey = trim((string)($params['dedupe_key'] ?? ''));
        if ($dedupeKey !== '') {
            $chk = $pdo->prepare('SELECT id FROM events WHERE dedupe_key = ? LIMIT 1');
            $chk->execute([$dedupeKey]);
            if ($chk->fetchColumn()) {
                return ['tracked' => false, 'reason' => 'deduplicated'];
            }
        }

        $path = $this->normalizePath((string)($params['url'] ?? ($params['path'] ?? ($srv['REQUEST_URI'] ?? '/'))));
        $isConversion = (bool)($params['is_conversion'] ?? ($cleanName === 'purchase'));
        $value = round((float)($params['value'] ?? 0.0), 2);
        $currency = strtoupper(substr(trim((string)($params['currency'] ?? 'USD')), 0, 8));
        $metaJson = !empty($params['metadata']) && is_array($params['metadata'])
            ? (string)json_encode($params['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : '';

        // Link to existing session by explicit session_id or latest visitor session
        $sessionId = isset($params['session_id']) ? (int)$params['session_id'] : null;
        $session = null;
        if ($sessionId) {
            $sStmt = $pdo->prepare('SELECT id, source, channel FROM sessions WHERE id = ? LIMIT 1');
            $sStmt->execute([$sessionId]);
            $session = $sStmt->fetch();
        } else {
            $sStmt = $pdo->prepare('SELECT id, source, channel FROM sessions WHERE visitor_hash = ? AND day = ? ORDER BY last_seen_ts DESC LIMIT 1');
            $sStmt->execute([$visitorHash, $day]);
            $session = $sStmt->fetch();
        }

        $source = (string)($params['source'] ?? ($session['source'] ?? 'Direct'));
        $channel = (string)($params['channel'] ?? ($session['channel'] ?? 'Direct'));
        $resolvedSessionId = $session ? (int)$session['id'] : null;

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO events (day, session_id, visitor_hash, event_name, path, source, channel, is_conversion, event_value, currency, dedupe_key, meta_json, created_ts)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $day, $resolvedSessionId, $visitorHash, $cleanName, $path,
                $source, $channel, $isConversion ? 1 : 0, $value, $currency, $dedupeKey, $metaJson, $now,
            ]);

            if ($resolvedSessionId !== null) {
                $pdo->prepare(
                    'UPDATE sessions
                     SET events_count = events_count + 1,
                         conversions = conversions + ?,
                         revenue = revenue + ?,
                         is_engaged = CASE WHEN ? = 1 THEN 1 ELSE is_engaged END,
                         last_seen_ts = MAX(last_seen_ts, ?)
                     WHERE id = ?'
                )->execute([$isConversion ? 1 : 0, $isConversion ? $value : 0.0, $isConversion ? 1 : 0, $now, $resolvedSessionId]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'tracked' => true,
            'event' => $cleanName,
            'is_conversion' => $isConversion,
            'value' => $value,
            'session_id' => $resolvedSessionId,
            'source' => $source,
            'channel' => $channel,
        ];
    }

    /**
     * Convenience drop-in HTTP JSON handler for `medel-analytics.js` beacon requests.
     */
    public function handleHttpBeacon(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        $raw = (string)file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $data = $_POST;
        }

        $type = (string)($data['type'] ?? 'pageview');
        if ($type === 'heartbeat') {
            $ok = $this->trackHeartbeat($data);
            echo json_encode(['success' => $ok]);
            return;
        }

        if ($type === 'event') {
            $name = (string)($data['name'] ?? '');
            $res = $this->trackEvent($name, $data);
            echo json_encode(['success' => true] + $res);
            return;
        }

        $res = $this->trackPageView($data);
        echo json_encode(['success' => true] + $res);
    }

    public function getFullDashboard(string $fromDay, string $toDay): array
    {
        return [
            'realtime' => $this->reports->getRealtime(5),
            'overview' => $this->reports->getOverview($fromDay, $toDay),
            'acquisition' => $this->reports->getChannelsAndSources($fromDay, $toDay, 25),
            'pages' => $this->reports->getTopPages($fromDay, $toDay, 25),
            'geo_tech' => $this->reports->getGeographyAndTech($fromDay, $toDay, 15),
            'events_funnel' => $this->reports->getEventsAndFunnel($fromDay, $toDay),
            'storage' => $this->storage->getStorageStats(),
        ];
    }

    public function runMaintenance(?int $overrideRetentionDays = null): array
    {
        return $this->storage->runMaintenance($overrideRetentionDays);
    }

    public function getStorageStats(): array
    {
        return $this->storage->getStorageStats();
    }

    private function normalizePath(string $url): string
    {
        $path = (string)(parse_url(trim($url), PHP_URL_PATH) ?? '/');
        if ($path === '') {
            $path = '/';
        }
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        return substr($path, 0, 255);
    }

    private function maybeRunProbabilisticMaintenance(): void
    {
        $prob = $this->config->autoRollupProbability;
        if ($prob <= 0) {
            return;
        }
        if (random_int(1, 100) <= $prob) {
            try {
                $this->storage->runMaintenance();
            } catch (\Throwable $e) {
                // Non-blocking best-effort background cleanup
            }
        }
    }
}
