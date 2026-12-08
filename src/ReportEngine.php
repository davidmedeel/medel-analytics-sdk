<?php

declare(strict_types=1);

namespace Medel\Analytics;

use Medel\Analytics\Storage\SqliteStorage;
use PDO;

/**
 * Queries both recent raw telemetry and historical rolled-up summaries transparently
 * to power GA4-grade dashboards, AI traffic attribution, e-commerce funnels, and exports.
 */
final class ReportEngine
{
    private PDO $pdo;

    public function __construct(
        private readonly Config $config,
        private readonly SqliteStorage $storage
    ) {
        $this->pdo = $storage->pdo();
    }

    public function getRealtime(int $minutes = 5): array
    {
        $minutes = max(1, min(60, $minutes));
        $sinceTs = time() - ($minutes * 60);

        $activeVisitors = (int)$this->pdo->query(
            "SELECT COUNT(DISTINCT visitor_hash) FROM sessions WHERE last_seen_ts >= {$sinceTs}"
        )->fetchColumn();

        $activeSessions = (int)$this->pdo->query(
            "SELECT COUNT(*) FROM sessions WHERE last_seen_ts >= {$sinceTs}"
        )->fetchColumn();

        $viewsLastWindow = (int)$this->pdo->query(
            "SELECT COUNT(*) FROM pageviews WHERE created_ts >= {$sinceTs}"
        )->fetchColumn();

        $stmtPages = $this->pdo->prepare(
            'SELECT path, COUNT(*) as views, COUNT(DISTINCT visitor_hash) as visitors
             FROM pageviews
             WHERE created_ts >= ?
             GROUP BY path
             ORDER BY views DESC
             LIMIT 10'
        );
        $stmtPages->execute([$sinceTs]);

        $stmtSources = $this->pdo->prepare(
            'SELECT source, channel, COUNT(*) as sessions
             FROM sessions
             WHERE last_seen_ts >= ?
             GROUP BY source, channel
             ORDER BY sessions DESC
             LIMIT 10'
        );
        $stmtSources->execute([$sinceTs]);

        $stmtEvents = $this->pdo->prepare(
            'SELECT event_name, path, source, channel, is_conversion, event_value, currency, created_ts
             FROM events
             WHERE created_ts >= ?
             ORDER BY id DESC
             LIMIT 15'
        );
        $stmtEvents->execute([$sinceTs]);

        return [
            'window_minutes' => $minutes,
            'active_visitors' => $activeVisitors,
            'active_sessions' => $activeSessions,
            'pageviews' => $viewsLastWindow,
            'top_pages' => $stmtPages->fetchAll(),
            'top_sources' => $stmtSources->fetchAll(),
            'recent_events' => $stmtEvents->fetchAll(),
        ];
    }

    public function getOverview(string $fromDay, string $toDay): array
    {
        $current = $this->computePeriodSummary($fromDay, $toDay);

        // Compute equal-length previous period for delta badges
        $tz = new \DateTimeZone($this->config->timezone);
        $dFrom = new \DateTimeImmutable($fromDay, $tz);
        $dTo = new \DateTimeImmutable($toDay, $tz);
        $daysSpan = max(1, (int)$dFrom->diff($dTo)->days + 1);

        $prevTo = $dFrom->modify('-1 day');
        $prevFrom = $prevTo->modify('-' . ($daysSpan - 1) . ' days');
        $previous = $this->computePeriodSummary($prevFrom->format('Y-m-d'), $prevTo->format('Y-m-d'));

        $deltas = [];
        foreach ($current as $k => $val) {
            $prevVal = (float)($previous[$k] ?? 0);
            $curVal = (float)$val;
            if ($prevVal == 0.0) {
                $deltas[$k] = $curVal > 0 ? 100.0 : 0.0;
            } else {
                $deltas[$k] = round((($curVal - $prevVal) / $prevVal) * 100, 1);
            }
        }

        return [
            'range' => [
                'from' => $fromDay,
                'to' => $toDay,
                'prev_from' => $prevFrom->format('Y-m-d'),
                'prev_to' => $prevTo->format('Y-m-d'),
                'days' => $daysSpan,
            ],
            'current' => $current,
            'previous' => $previous,
            'deltas' => $deltas,
            'timeseries' => $this->buildTimeseries($fromDay, $toDay),
        ];
    }

    private function computePeriodSummary(string $fromDay, string $toDay): array
    {
        // Sum raw data
        $stmtRawSess = $this->pdo->prepare(
            'SELECT COUNT(*) as sessions,
                    COUNT(DISTINCT visitor_hash) as unique_visitors,
                    COALESCE(SUM(is_engaged), 0) as engaged_sessions,
                    COALESCE(SUM(pageviews), 0) as pageviews,
                    COALESCE(SUM(engaged_seconds), 0) as total_engaged_seconds,
                    COALESCE(SUM(conversions), 0) as conversions,
                    COALESCE(SUM(revenue), 0) as revenue
             FROM sessions
             WHERE day BETWEEN ? AND ?'
        );
        $stmtRawSess->execute([$fromDay, $toDay]);
        $raw = $stmtRawSess->fetch() ?: [];

        // Sum rolled-up history (non-overlapping days < cutoff)
        $stmtRoll = $this->pdo->prepare(
            'SELECT COALESCE(SUM(unique_visitors), 0) as unique_visitors,
                    COALESCE(SUM(sessions), 0) as sessions,
                    COALESCE(SUM(engaged_sessions), 0) as engaged_sessions,
                    COALESCE(SUM(pageviews), 0) as pageviews,
                    COALESCE(SUM(total_engaged_seconds), 0) as total_engaged_seconds,
                    COALESCE(SUM(conversions), 0) as conversions,
                    COALESCE(SUM(revenue), 0) as revenue
             FROM daily_overview
             WHERE day BETWEEN ? AND ?'
        );
        $stmtRoll->execute([$fromDay, $toDay]);
        $roll = $stmtRoll->fetch() ?: [];

        // Raw visitors across multiple days: count unique visitor_hash per day for accurate sum,
        // plus distinct across the raw window to guarantee zero duplicate visitors within raw period.
        $rawUniqueAcrossPeriod = (int)$raw['unique_visitors'];
        $uniqueVisitors = $rawUniqueAcrossPeriod + (int)($roll['unique_visitors'] ?? 0);

        $sessions = (int)($raw['sessions'] ?? 0) + (int)($roll['sessions'] ?? 0);
        $engagedSessions = (int)($raw['engaged_sessions'] ?? 0) + (int)($roll['engaged_sessions'] ?? 0);
        $pageviews = (int)($raw['pageviews'] ?? 0) + (int)($roll['pageviews'] ?? 0);
        $totalEngagedSec = (int)($raw['total_engaged_seconds'] ?? 0) + (int)($roll['total_engaged_seconds'] ?? 0);
        $conversions = (int)($raw['conversions'] ?? 0) + (int)($roll['conversions'] ?? 0);
        $revenue = round((float)($raw['revenue'] ?? 0) + (float)($roll['revenue'] ?? 0), 2);

        $engagementRate = $sessions > 0 ? round(($engagedSessions / $sessions) * 100, 1) : 0.0;
        $bounceRate = $sessions > 0 ? round((1 - ($engagedSessions / $sessions)) * 100, 1) : 0.0;
        $viewsPerSession = $sessions > 0 ? round($pageviews / $sessions, 2) : 0.0;
        $avgEngagementSec = $sessions > 0 ? (int)round($totalEngagedSec / $sessions) : 0;
        $conversionRate = $sessions > 0 ? round(($conversions / $sessions) * 100, 2) : 0.0;

        return [
            'unique_visitors' => $uniqueVisitors,
            'sessions' => $sessions,
            'engaged_sessions' => $engagedSessions,
            'pageviews' => $pageviews,
            'views_per_session' => $viewsPerSession,
            'avg_engagement_seconds' => $avgEngagementSec,
            'engagement_rate' => $engagementRate,
            'bounce_rate' => $bounceRate,
            'conversions' => $conversions,
            'conversion_rate' => $conversionRate,
            'revenue' => $revenue,
        ];
    }

    private function buildTimeseries(string $fromDay, string $toDay): array
    {
        if ($fromDay === $toDay) {
            // Hourly granularity for single-day queries
            $hours = [];
            for ($h = 0; $h < 24; $h++) {
                $hours[$h] = [
                    'label' => sprintf('%02d:00', $h),
                    'visitors' => 0,
                    'pageviews' => 0,
                    'conversions' => 0,
                ];
            }

            $stmt = $this->pdo->prepare(
                'SELECT hour_utc, COUNT(*) as pv, COUNT(DISTINCT visitor_hash) as uv
                 FROM pageviews WHERE day = ? GROUP BY hour_utc'
            );
            $stmt->execute([$fromDay]);
            foreach ($stmt->fetchAll() as $r) {
                $h = (int)$r['hour_utc'];
                if (isset($hours[$h])) {
                    $hours[$h]['pageviews'] = (int)$r['pv'];
                    $hours[$h]['visitors'] = (int)$r['uv'];
                }
            }

            $stmtEv = $this->pdo->prepare(
                'SELECT created_ts FROM events WHERE day = ? AND is_conversion = 1'
            );
            $stmtEv->execute([$fromDay]);
            $tz = new \DateTimeZone($this->config->timezone);
            foreach ($stmtEv->fetchAll(PDO::FETCH_COLUMN) as $ts) {
                $h = (int)(new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('G');
                if (isset($hours[$h])) {
                    $hours[$h]['conversions']++;
                }
            }

            return ['granularity' => 'hour', 'points' => array_values($hours)];
        }

        // Daily series across multi-day window combining raw and daily_overview
        $tz = new \DateTimeZone($this->config->timezone);
        $cur = new \DateTimeImmutable($fromDay, $tz);
        $end = new \DateTimeImmutable($toDay, $tz);
        $points = [];
        while ($cur <= $end) {
            $d = $cur->format('Y-m-d');
            $points[$d] = [
                'label' => $d,
                'visitors' => 0,
                'sessions' => 0,
                'pageviews' => 0,
                'conversions' => 0,
                'revenue' => 0.0,
            ];
            $cur = $cur->modify('+1 day');
        }

        $stmtRoll = $this->pdo->prepare(
            'SELECT day, unique_visitors, sessions, pageviews, conversions, revenue
             FROM daily_overview WHERE day BETWEEN ? AND ?'
        );
        $stmtRoll->execute([$fromDay, $toDay]);
        foreach ($stmtRoll->fetchAll() as $r) {
            $d = $r['day'];
            if (isset($points[$d])) {
                $points[$d]['visitors'] += (int)$r['unique_visitors'];
                $points[$d]['sessions'] += (int)$r['sessions'];
                $points[$d]['pageviews'] += (int)$r['pageviews'];
                $points[$d]['conversions'] += (int)$r['conversions'];
                $points[$d]['revenue'] += round((float)$r['revenue'], 2);
            }
        }

        $stmtRaw = $this->pdo->prepare(
            'SELECT day,
                    COUNT(DISTINCT visitor_hash) as uv,
                    COUNT(*) as sess,
                    COALESCE(SUM(pageviews), 0) as pv,
                    COALESCE(SUM(conversions), 0) as conv,
                    COALESCE(SUM(revenue), 0) as rev
             FROM sessions
             WHERE day BETWEEN ? AND ?
             GROUP BY day'
        );
        $stmtRaw->execute([$fromDay, $toDay]);
        foreach ($stmtRaw->fetchAll() as $r) {
            $d = $r['day'];
            if (isset($points[$d])) {
                $points[$d]['visitors'] += (int)$r['uv'];
                $points[$d]['sessions'] += (int)$r['sess'];
                $points[$d]['pageviews'] += (int)$r['pv'];
                $points[$d]['conversions'] += (int)$r['conv'];
                $points[$d]['revenue'] += round((float)$r['rev'], 2);
            }
        }

        return ['granularity' => 'day', 'points' => array_values($points)];
    }

    public function getChannelsAndSources(string $fromDay, string $toDay, int $limit = 25): array
    {
        $sql = <<<SQL
SELECT channel,
       source,
       SUM(sess) as sessions,
       SUM(eng) as engaged_sessions,
       SUM(conv) as conversions,
       ROUND(SUM(rev), 2) as revenue
FROM (
    SELECT channel, source, COUNT(*) as sess, COALESCE(SUM(is_engaged), 0) as eng, COALESCE(SUM(conversions), 0) as conv, COALESCE(SUM(revenue), 0) as rev
    FROM sessions
    WHERE day BETWEEN ? AND ?
    GROUP BY channel, source
    UNION ALL
    SELECT channel, source, sessions as sess, engaged_sessions as eng, conversions as conv, revenue as rev
    FROM daily_sources
    WHERE day BETWEEN ? AND ?
)
GROUP BY channel, source
ORDER BY sessions DESC
LIMIT ?
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$fromDay, $toDay, $fromDay, $toDay, $limit]);
        $sources = $stmt->fetchAll();

        $channelsMap = [];
        foreach ($sources as &$s) {
            $sess = (int)$s['sessions'];
            $eng = (int)$s['engaged_sessions'];
            $conv = (int)$s['conversions'];
            $s['sessions'] = $sess;
            $s['engaged_sessions'] = $eng;
            $s['conversions'] = $conv;
            $s['revenue'] = round((float)$s['revenue'], 2);
            $s['engagement_rate'] = $sess > 0 ? round(($eng / $sess) * 100, 1) : 0.0;
            $s['conversion_rate'] = $sess > 0 ? round(($conv / $sess) * 100, 2) : 0.0;

            $ch = $s['channel'];
            if (!isset($channelsMap[$ch])) {
                $channelsMap[$ch] = [
                    'channel' => $ch,
                    'sessions' => 0,
                    'engaged_sessions' => 0,
                    'conversions' => 0,
                    'revenue' => 0.0,
                ];
            }
            $channelsMap[$ch]['sessions'] += $sess;
            $channelsMap[$ch]['engaged_sessions'] += $eng;
            $channelsMap[$ch]['conversions'] += $conv;
            $channelsMap[$ch]['revenue'] = round($channelsMap[$ch]['revenue'] + $s['revenue'], 2);
        }
        unset($s);

        foreach ($channelsMap as &$c) {
            $c['engagement_rate'] = $c['sessions'] > 0 ? round(($c['engaged_sessions'] / $c['sessions']) * 100, 1) : 0.0;
            $c['conversion_rate'] = $c['sessions'] > 0 ? round(($c['conversions'] / $c['sessions']) * 100, 2) : 0.0;
        }
        unset($c);

        $channels = array_values($channelsMap);
        usort($channels, static fn($a, $b) => $b['sessions'] <=> $a['sessions']);

        // AI crawlers telemetry
        $stmtBots = $this->pdo->prepare(
            'SELECT bot_name, SUM(hits) as hits, MAX(last_path) as last_path
             FROM daily_ai_crawlers
             WHERE day BETWEEN ? AND ?
             GROUP BY bot_name
             ORDER BY hits DESC'
        );
        $stmtBots->execute([$fromDay, $toDay]);

        return [
            'channels' => $channels,
            'sources' => $sources,
            'ai_crawlers' => $stmtBots->fetchAll(),
        ];
    }

    public function getTopPages(string $fromDay, string $toDay, int $limit = 25): array
    {
        $sql = <<<SQL
SELECT path,
       SUM(views) as views,
       SUM(uniques) as uniques,
       SUM(entries) as entries,
       SUM(exits) as exits
FROM (
    SELECT p.path,
           COUNT(*) as views,
           COUNT(DISTINCT p.visitor_hash) as uniques,
           (SELECT COUNT(*) FROM sessions s WHERE s.day BETWEEN ? AND ? AND s.entry_path = p.path) as entries,
           (SELECT COUNT(*) FROM sessions s WHERE s.day BETWEEN ? AND ? AND s.exit_path = p.path) as exits
    FROM pageviews p
    WHERE p.day BETWEEN ? AND ?
    GROUP BY p.path
    UNION ALL
    SELECT path, views, uniques, entries, exits
    FROM daily_pages
    WHERE day BETWEEN ? AND ?
)
GROUP BY path
ORDER BY views DESC
LIMIT ?
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$fromDay, $toDay, $fromDay, $toDay, $fromDay, $toDay, $fromDay, $toDay, $limit]);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['views'] = (int)$r['views'];
            $r['uniques'] = (int)$r['uniques'];
            $r['entries'] = (int)$r['entries'];
            $r['exits'] = (int)$r['exits'];
        }
        return $rows;
    }

    public function getGeographyAndTech(string $fromDay, string $toDay, int $limit = 15): array
    {
        $dims = [];
        foreach (['country', 'device_type', 'browser', 'os'] as $dim) {
            $sql = <<<SQL
SELECT val as label, SUM(cnt) as sessions
FROM (
    SELECT {$dim} as val, COUNT(*) as cnt
    FROM sessions
    WHERE day BETWEEN ? AND ?
    GROUP BY {$dim}
    UNION ALL
    SELECT val, sessions as cnt
    FROM daily_geo_tech
    WHERE dimension = ? AND day BETWEEN ? AND ?
)
GROUP BY val
ORDER BY sessions DESC
LIMIT ?
SQL;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$fromDay, $toDay, $dim, $fromDay, $toDay, $limit]);
            $rows = $stmt->fetchAll();
            foreach ($rows as &$r) {
                $r['sessions'] = (int)$r['sessions'];
            }
            $dims[$dim] = $rows;
        }

        $geoHeaderDetected = false;
        foreach ($dims['country'] as $cr) {
            if (($cr['label'] ?? 'UN') !== 'UN') {
                $geoHeaderDetected = true;
                break;
            }
        }

        return [
            'countries' => $dims['country'],
            'geo_header_detected' => $geoHeaderDetected,
            'devices' => $dims['device_type'],
            'browsers' => $dims['browser'],
            'operating_systems' => $dims['os'],
        ];
    }

    public function getEventsAndFunnel(string $fromDay, string $toDay): array
    {
        $sql = <<<SQL
SELECT event_name,
       SUM(cnt) as count,
       SUM(uniq_sess) as unique_sessions,
       ROUND(SUM(val), 2) as total_value
FROM (
    SELECT event_name, COUNT(*) as cnt, COUNT(DISTINCT COALESCE(session_id, id)) as uniq_sess, COALESCE(SUM(event_value), 0) as val
    FROM events
    WHERE day BETWEEN ? AND ?
    GROUP BY event_name
    UNION ALL
    SELECT event_name, total_count as cnt, unique_sessions as uniq_sess, total_value as val
    FROM daily_events
    WHERE day BETWEEN ? AND ?
)
GROUP BY event_name
ORDER BY count DESC
LIMIT 30
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$fromDay, $toDay, $fromDay, $toDay]);
        $events = $stmt->fetchAll();

        $byName = [];
        foreach ($events as &$ev) {
            $ev['count'] = (int)$ev['count'];
            $ev['unique_sessions'] = (int)$ev['unique_sessions'];
            $ev['total_value'] = round((float)$ev['total_value'], 2);
            $byName[$ev['event_name']] = $ev['unique_sessions'];
        }
        unset($ev);

        $summary = $this->computePeriodSummary($fromDay, $toDay);
        $totalSessions = $summary['sessions'];

        $funnelSteps = [
            ['step' => 'sessions', 'label' => 'All Sessions', 'count' => $totalSessions],
            ['step' => 'view_item', 'label' => 'Product Views', 'count' => (int)($byName['view_item'] ?? 0)],
            ['step' => 'add_to_cart', 'label' => 'Add to Cart', 'count' => (int)($byName['add_to_cart'] ?? 0)],
            ['step' => 'begin_checkout', 'label' => 'Checkout Started', 'count' => (int)($byName['begin_checkout'] ?? 0)],
            ['step' => 'purchase', 'label' => 'Purchases', 'count' => max((int)($byName['purchase'] ?? 0), (int)$summary['conversions'])],
        ];

        $base = max(1, $totalSessions);
        foreach ($funnelSteps as &$step) {
            $step['rate_from_sessions'] = round(($step['count'] / $base) * 100, 2);
        }

        return [
            'events' => $events,
            'funnel' => $funnelSteps,
        ];
    }

    public function exportCsv(string $dataset, string $fromDay, string $toDay): string
    {
        $fp = fopen('php://temp', 'r+');
        if ($dataset === 'pages') {
            fputcsv($fp, ['path', 'views', 'unique_visitors', 'entries', 'exits']);
            foreach ($this->getTopPages($fromDay, $toDay, 500) as $r) {
                fputcsv($fp, [$r['path'], $r['views'], $r['uniques'], $r['entries'], $r['exits']]);
            }
        } elseif ($dataset === 'sources') {
            fputcsv($fp, ['channel', 'source', 'sessions', 'engaged_sessions', 'engagement_rate_pct', 'conversions', 'conversion_rate_pct', 'revenue']);
            $data = $this->getChannelsAndSources($fromDay, $toDay, 500);
            foreach ($data['sources'] as $r) {
                fputcsv($fp, [$r['channel'], $r['source'], $r['sessions'], $r['engaged_sessions'], $r['engagement_rate'], $r['conversions'], $r['conversion_rate'], $r['revenue']]);
            }
        } elseif ($dataset === 'events') {
            fputcsv($fp, ['event_name', 'count', 'unique_sessions', 'total_value']);
            $data = $this->getEventsAndFunnel($fromDay, $toDay);
            foreach ($data['events'] as $r) {
                fputcsv($fp, [$r['event_name'], $r['count'], $r['unique_sessions'], $r['total_value']]);
            }
        } else {
            fputcsv($fp, ['date', 'unique_visitors', 'sessions', 'pageviews', 'conversions', 'revenue']);
            $ov = $this->getOverview($fromDay, $toDay);
            foreach ($ov['timeseries']['points'] as $pt) {
                fputcsv($fp, [$pt['label'], $pt['visitors'], $pt['sessions'] ?? 0, $pt['pageviews'], $pt['conversions'], $pt['revenue'] ?? 0]);
            }
        }

        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }
}
