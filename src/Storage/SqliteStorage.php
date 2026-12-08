<?php

declare(strict_types=1);

namespace Medel\Analytics\Storage;

use Medel\Analytics\Config;
use PDO;

/**
 * Compact SQLite (WAL) storage engine with automatic daily roll-up,
 * non-blocking file locking for concurrent safety, and incremental vacuuming.
 */
final class SqliteStorage
{
    private PDO $pdo;

    public function __construct(private readonly Config $config)
    {
        $dir = dirname($config->dbPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create analytics directory: ' . $dir);
        }

        $this->pdo = new PDO('sqlite:' . $config->dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec('PRAGMA auto_vacuum = INCREMENTAL;');
        $this->pdo->exec('PRAGMA journal_mode = WAL;');
        $this->pdo->exec('PRAGMA synchronous = NORMAL;');
        $this->pdo->exec('PRAGMA temp_store = MEMORY;');
        $this->pdo->exec('PRAGMA busy_timeout = 5000;');
        $this->pdo->exec('PRAGMA foreign_keys = ON;');

        $this->migrate();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS meta (
    k TEXT PRIMARY KEY,
    v TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS visitors_daily (
    day TEXT NOT NULL,
    visitor_hash TEXT NOT NULL,
    first_seen_ts INTEGER NOT NULL,
    PRIMARY KEY (day, visitor_hash)
) WITHOUT ROWID;

CREATE TABLE IF NOT EXISTS sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    day TEXT NOT NULL,
    visitor_hash TEXT NOT NULL,
    source TEXT NOT NULL,
    channel TEXT NOT NULL,
    referrer_domain TEXT NOT NULL DEFAULT '',
    utm_campaign TEXT NOT NULL DEFAULT '',
    entry_path TEXT NOT NULL,
    exit_path TEXT NOT NULL,
    country TEXT NOT NULL DEFAULT 'UN',
    device_type TEXT NOT NULL DEFAULT 'desktop',
    browser TEXT NOT NULL DEFAULT 'Other',
    os TEXT NOT NULL DEFAULT 'Other',
    screen_res TEXT NOT NULL DEFAULT '',
    pageviews INTEGER NOT NULL DEFAULT 1,
    events_count INTEGER NOT NULL DEFAULT 0,
    conversions INTEGER NOT NULL DEFAULT 0,
    revenue REAL NOT NULL DEFAULT 0,
    engaged_seconds INTEGER NOT NULL DEFAULT 0,
    max_scroll INTEGER NOT NULL DEFAULT 0,
    is_engaged INTEGER NOT NULL DEFAULT 0,
    started_ts INTEGER NOT NULL,
    last_seen_ts INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_sessions_visitor_last ON sessions (visitor_hash, last_seen_ts DESC);
CREATE INDEX IF NOT EXISTS idx_sessions_day ON sessions (day);
CREATE INDEX IF NOT EXISTS idx_sessions_last_seen ON sessions (last_seen_ts);

CREATE TABLE IF NOT EXISTS pageviews (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    day TEXT NOT NULL,
    hour_utc INTEGER NOT NULL,
    session_id INTEGER NOT NULL,
    visitor_hash TEXT NOT NULL,
    path TEXT NOT NULL,
    page_title TEXT NOT NULL DEFAULT '',
    created_ts INTEGER NOT NULL,
    FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_pageviews_day_path ON pageviews (day, path);
CREATE INDEX IF NOT EXISTS idx_pageviews_session ON pageviews (session_id);
CREATE INDEX IF NOT EXISTS idx_pageviews_ts ON pageviews (created_ts);

CREATE TABLE IF NOT EXISTS events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    day TEXT NOT NULL,
    session_id INTEGER,
    visitor_hash TEXT NOT NULL,
    event_name TEXT NOT NULL,
    path TEXT NOT NULL DEFAULT '/',
    source TEXT NOT NULL DEFAULT 'Direct',
    channel TEXT NOT NULL DEFAULT 'Direct',
    is_conversion INTEGER NOT NULL DEFAULT 0,
    event_value REAL NOT NULL DEFAULT 0,
    currency TEXT NOT NULL DEFAULT 'USD',
    dedupe_key TEXT NOT NULL DEFAULT '',
    meta_json TEXT NOT NULL DEFAULT '',
    created_ts INTEGER NOT NULL,
    FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_events_day_name ON events (day, event_name);
CREATE INDEX IF NOT EXISTS idx_events_ts ON events (created_ts);
CREATE UNIQUE INDEX IF NOT EXISTS idx_events_dedupe ON events (dedupe_key) WHERE dedupe_key != '';

CREATE TABLE IF NOT EXISTS daily_overview (
    day TEXT PRIMARY KEY,
    unique_visitors INTEGER NOT NULL DEFAULT 0,
    sessions INTEGER NOT NULL DEFAULT 0,
    engaged_sessions INTEGER NOT NULL DEFAULT 0,
    pageviews INTEGER NOT NULL DEFAULT 0,
    total_engaged_seconds INTEGER NOT NULL DEFAULT 0,
    conversions INTEGER NOT NULL DEFAULT 0,
    revenue REAL NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS daily_pages (
    day TEXT NOT NULL,
    path TEXT NOT NULL,
    views INTEGER NOT NULL DEFAULT 0,
    uniques INTEGER NOT NULL DEFAULT 0,
    entries INTEGER NOT NULL DEFAULT 0,
    exits INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (day, path)
) WITHOUT ROWID;

CREATE TABLE IF NOT EXISTS daily_sources (
    day TEXT NOT NULL,
    channel TEXT NOT NULL,
    source TEXT NOT NULL,
    sessions INTEGER NOT NULL DEFAULT 0,
    engaged_sessions INTEGER NOT NULL DEFAULT 0,
    conversions INTEGER NOT NULL DEFAULT 0,
    revenue REAL NOT NULL DEFAULT 0,
    PRIMARY KEY (day, channel, source)
) WITHOUT ROWID;

CREATE TABLE IF NOT EXISTS daily_geo_tech (
    day TEXT NOT NULL,
    dimension TEXT NOT NULL,
    val TEXT NOT NULL,
    sessions INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (day, dimension, val)
) WITHOUT ROWID;

CREATE TABLE IF NOT EXISTS daily_events (
    day TEXT NOT NULL,
    event_name TEXT NOT NULL,
    total_count INTEGER NOT NULL DEFAULT 0,
    unique_sessions INTEGER NOT NULL DEFAULT 0,
    total_value REAL NOT NULL DEFAULT 0,
    PRIMARY KEY (day, event_name)
) WITHOUT ROWID;

CREATE TABLE IF NOT EXISTS daily_ai_crawlers (
    day TEXT NOT NULL,
    bot_name TEXT NOT NULL,
    hits INTEGER NOT NULL DEFAULT 0,
    last_path TEXT NOT NULL DEFAULT '/',
    PRIMARY KEY (day, bot_name)
) WITHOUT ROWID;
SQL
        );

        // Safe upgrade for existing v1.0.0 databases missing last_path
        $cols = $this->pdo->query("PRAGMA table_info(daily_ai_crawlers)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('last_path', $cols, true)) {
            $this->pdo->exec("ALTER TABLE daily_ai_crawlers ADD COLUMN last_path TEXT NOT NULL DEFAULT '/'");
        }
    }

    public function getDailySalt(string $dayYmd): string
    {
        $key = 'salt_' . $dayYmd;
        $stmt = $this->pdo->prepare('SELECT v FROM meta WHERE k = ?');
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        if (is_string($val) && $val !== '') {
            return $val;
        }

        $salt = bin2hex(random_bytes(16));
        $ins = $this->pdo->prepare('INSERT OR IGNORE INTO meta (k, v) VALUES (?, ?)');
        $ins->execute([$key, $salt]);

        $stmt->execute([$key]);
        return (string)$stmt->fetchColumn();
    }

    public function recordAiCrawler(string $dayYmd, string $botName, string $path = '/'): void
    {
        $cleanPath = substr($path !== '' ? $path : '/', 0, 255);
        $stmt = $this->pdo->prepare(
            'INSERT INTO daily_ai_crawlers (day, bot_name, hits, last_path) VALUES (?, ?, 1, ?)
             ON CONFLICT(day, bot_name) DO UPDATE SET hits = hits + 1, last_path = excluded.last_path'
        );
        $stmt->execute([$dayYmd, $botName, $cleanPath]);
    }

    /**
     * Rolls up raw records older than $retentionDays into compact daily summary tables,
     * protected by a non-blocking exclusive lock so concurrent writers never collide.
     *
     * @return array{cutoff_day: string, rolled_days: int, pruned_pageviews: int, pruned_sessions: int, pruned_events: int, skipped_locked?: bool}
     */
    public function runMaintenance(?int $overrideRetentionDays = null): array
    {
        $days = max(1, $overrideRetentionDays ?? $this->config->retentionDays);
        $cutoffDay = (new \DateTimeImmutable('now', new \DateTimeZone($this->config->timezone)))
            ->modify("-{$days} days")
            ->format('Y-m-d');

        $lockPath = $this->config->dbPath . '.maintenance.lock';
        $lockFp = @fopen($lockPath, 'c');
        if ($lockFp === false || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
            if (is_resource($lockFp)) {
                @fclose($lockFp);
            }
            return [
                'cutoff_day' => $cutoffDay,
                'rolled_days' => 0,
                'pruned_pageviews' => 0,
                'pruned_sessions' => 0,
                'pruned_events' => 0,
                'skipped_locked' => true,
            ];
        }

        try {
            $daysStmt = $this->pdo->prepare('SELECT DISTINCT day FROM sessions WHERE day < ? ORDER BY day ASC');
            $daysStmt->execute([$cutoffDay]);
            $expiredDays = $daysStmt->fetchAll(PDO::FETCH_COLUMN);

            $rolledDays = 0;
            $prunedPageviews = 0;
            $prunedSessions = 0;
            $prunedEvents = 0;

            $this->pdo->beginTransaction();
            try {
                foreach ($expiredDays as $d) {
                    $this->pdo->prepare(
                        'INSERT INTO daily_overview (day, unique_visitors, sessions, engaged_sessions, pageviews, total_engaged_seconds, conversions, revenue)
                         SELECT ?,
                                (SELECT COUNT(*) FROM visitors_daily WHERE day = ?),
                                COUNT(*),
                                COALESCE(SUM(is_engaged), 0),
                                COALESCE(SUM(pageviews), 0),
                                COALESCE(SUM(engaged_seconds), 0),
                                COALESCE(SUM(conversions), 0),
                                COALESCE(SUM(revenue), 0)
                         FROM sessions WHERE day = ?
                         ON CONFLICT(day) DO UPDATE SET
                            unique_visitors = excluded.unique_visitors,
                            sessions = excluded.sessions,
                            engaged_sessions = excluded.engaged_sessions,
                            pageviews = excluded.pageviews,
                            total_engaged_seconds = excluded.total_engaged_seconds,
                            conversions = excluded.conversions,
                            revenue = excluded.revenue'
                    )->execute([$d, $d, $d]);

                    $this->pdo->prepare(
                        'INSERT INTO daily_pages (day, path, views, uniques, entries, exits)
                         SELECT p.day,
                                p.path,
                                COUNT(*) as views,
                                COUNT(DISTINCT p.visitor_hash) as uniques,
                                (SELECT COUNT(*) FROM sessions s WHERE s.day = p.day AND s.entry_path = p.path),
                                (SELECT COUNT(*) FROM sessions s WHERE s.day = p.day AND s.exit_path = p.path)
                         FROM pageviews p
                         WHERE p.day = ?
                         GROUP BY p.day, p.path
                         ON CONFLICT(day, path) DO UPDATE SET
                            views = excluded.views,
                            uniques = excluded.uniques,
                            entries = excluded.entries,
                            exits = excluded.exits'
                    )->execute([$d]);

                    $this->pdo->prepare(
                        'INSERT INTO daily_sources (day, channel, source, sessions, engaged_sessions, conversions, revenue)
                         SELECT day, channel, source, COUNT(*), COALESCE(SUM(is_engaged), 0), COALESCE(SUM(conversions), 0), COALESCE(SUM(revenue), 0)
                         FROM sessions WHERE day = ?
                         GROUP BY day, channel, source
                         ON CONFLICT(day, channel, source) DO UPDATE SET
                            sessions = excluded.sessions,
                            engaged_sessions = excluded.engaged_sessions,
                            conversions = excluded.conversions,
                            revenue = excluded.revenue'
                    )->execute([$d]);

                    foreach (['country', 'device_type', 'browser', 'os'] as $dim) {
                        $this->pdo->prepare(
                            "INSERT INTO daily_geo_tech (day, dimension, val, sessions)
                             SELECT day, ?, {$dim}, COUNT(*)
                             FROM sessions WHERE day = ?
                             GROUP BY day, {$dim}
                             ON CONFLICT(day, dimension, val) DO UPDATE SET sessions = excluded.sessions"
                        )->execute([$dim, $d]);
                    }

                    $this->pdo->prepare(
                        'INSERT INTO daily_events (day, event_name, total_count, unique_sessions, total_value)
                         SELECT day, event_name, COUNT(*), COUNT(DISTINCT COALESCE(session_id, id)), COALESCE(SUM(event_value), 0)
                         FROM events WHERE day = ?
                         GROUP BY day, event_name
                         ON CONFLICT(day, event_name) DO UPDATE SET
                            total_count = excluded.total_count,
                            unique_sessions = excluded.unique_sessions,
                            total_value = excluded.total_value'
                    )->execute([$d]);

                    $rolledDays++;
                }

                $stmtDelPv = $this->pdo->prepare('DELETE FROM pageviews WHERE day < ?');
                $stmtDelPv->execute([$cutoffDay]);
                $prunedPageviews = $stmtDelPv->rowCount();

                $stmtDelEv = $this->pdo->prepare('DELETE FROM events WHERE day < ?');
                $stmtDelEv->execute([$cutoffDay]);
                $prunedEvents = $stmtDelEv->rowCount();

                $stmtDelSess = $this->pdo->prepare('DELETE FROM sessions WHERE day < ?');
                $stmtDelSess->execute([$cutoffDay]);
                $prunedSessions = $stmtDelSess->rowCount();

                $this->pdo->prepare('DELETE FROM visitors_daily WHERE day < ?')->execute([$cutoffDay]);

                $saltCutoff = 'salt_' . (new \DateTimeImmutable('now', new \DateTimeZone($this->config->timezone)))
                    ->modify('-7 days')->format('Y-m-d');
                $this->pdo->prepare("DELETE FROM meta WHERE k LIKE 'salt_%' AND k < ?")->execute([$saltCutoff]);

                $this->pdo->prepare(
                    "INSERT INTO meta (k, v) VALUES ('last_maintenance_at', ?)
                     ON CONFLICT(k) DO UPDATE SET v = excluded.v"
                )->execute([(new \DateTimeImmutable('now', new \DateTimeZone($this->config->timezone)))->format('c')]);

                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }

            $this->pdo->exec('PRAGMA incremental_vacuum(500);');

            return [
                'cutoff_day' => $cutoffDay,
                'rolled_days' => $rolledDays,
                'pruned_pageviews' => $prunedPageviews,
                'pruned_sessions' => $prunedSessions,
                'pruned_events' => $prunedEvents,
            ];
        } finally {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
    }

    public function getStorageStats(): array
    {
        clearstatcache(true, $this->config->dbPath);
        $bytes = is_file($this->config->dbPath) ? (int)filesize($this->config->dbPath) : 0;
        $walBytes = is_file($this->config->dbPath . '-wal') ? (int)filesize($this->config->dbPath . '-wal') : 0;

        $counts = [
            'raw_visitors_daily' => (int)$this->pdo->query('SELECT COUNT(*) FROM visitors_daily')->fetchColumn(),
            'raw_sessions' => (int)$this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn(),
            'raw_pageviews' => (int)$this->pdo->query('SELECT COUNT(*) FROM pageviews')->fetchColumn(),
            'raw_events' => (int)$this->pdo->query('SELECT COUNT(*) FROM events')->fetchColumn(),
            'rolled_up_days' => (int)$this->pdo->query('SELECT COUNT(*) FROM daily_overview')->fetchColumn(),
        ];

        $lastMaint = $this->pdo->query("SELECT v FROM meta WHERE k = 'last_maintenance_at'")->fetchColumn();

        return [
            'db_path' => $this->config->dbPath,
            'db_size_bytes' => $bytes + $walBytes,
            'db_size_mb' => round(($bytes + $walBytes) / 1048576, 3),
            'retention_days' => $this->config->retentionDays,
            'tracking_mode' => $this->config->trackingMode,
            'last_maintenance_at' => $lastMaint ?: null,
            'counts' => $counts,
        ];
    }
}
