<?php

declare(strict_types=1);

require_once __DIR__ . '/../autoload.php';

use Medel\Analytics\MedelAnalytics;

$tmpDb = sys_get_temp_dir() . '/medel_analytics_test_' . bin2hex(random_bytes(4)) . '.sqlite';
@unlink($tmpDb);

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "ASSERTION FAILED: $msg\n");
        exit(1);
    }
}

$analytics = new MedelAnalytics([
    'db_path' => $tmpDb,
    'secret_salt' => 'test-secret-salt-12345',
    'site_host' => 'embroidery.medel.es',
    'timezone' => 'UTC',
    'retention_days' => 30,
    'dedupe_seconds' => 2,
    'auto_rollup_probability' => 0,
]);

$humanUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/125.0.0.0 Safari/537.36';
$mobileUa = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1';
$now = time();
$today = gmdate('Y-m-d', $now);

// 1. Bot filtering & AI crawler telemetry
$botRes = $analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/',
    'ip' => '66.249.66.1',
    'user_agent' => 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)',
    'timestamp' => $now,
]);
assertTrue($botRes['tracked'] === false && $botRes['reason'] === 'bot', 'OAI-SearchBot must be excluded from human visits');
assertTrue($botRes['ai_crawler'] === 'OpenAI SearchBot', 'OAI-SearchBot crawler must be identified');

// 2. Non-repeating visitor across 3 pages from ChatGPT + rapid double-fire dedupe
$pv1 = $analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/catalog?utm_source=chatgpt.com',
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'country' => 'US',
    'timestamp' => $now,
]);
assertTrue($pv1['tracked'] === true, 'First ChatGPT visit must track');
assertTrue($pv1['source'] === 'ChatGPT' && $pv1['channel'] === 'AI Search', 'ChatGPT UTM must map to AI Search');

// Rapid accidental double-fire 1s later on same URL
$dup = $analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/catalog?utm_source=chatgpt.com',
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'timestamp' => $now + 1,
]);
assertTrue($dup['tracked'] === false && $dup['reason'] === 'deduplicated', 'Double-fire within 2s must deduplicate');

// Same visitor navigates to product page 15s later (same visitor_hash, same session, keeps ChatGPT attribution)
$pv2 = $analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/product/test-design',
    'referrer' => 'https://embroidery.medel.es/catalog',
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'country' => 'US',
    'timestamp' => $now + 15,
]);
assertTrue($pv2['tracked'] === true && $pv2['session_id'] === $pv1['session_id'], 'Same visitor must stay in single session');

// Heartbeat engagement + e-commerce funnel events + purchase dedupe
$hb = $analytics->trackHeartbeat([
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'engaged_seconds' => 42,
    'scroll_depth' => 85,
    'timestamp' => $now + 57,
]);
assertTrue($hb === true, 'Heartbeat must update active session');

$analytics->trackEvent('view_item', ['ip' => '198.51.100.10', 'user_agent' => $humanUa, 'value' => 4.99, 'timestamp' => $now + 20]);
$analytics->trackEvent('add_to_cart', ['ip' => '198.51.100.10', 'user_agent' => $humanUa, 'value' => 4.99, 'timestamp' => $now + 30]);
$analytics->trackEvent('begin_checkout', ['ip' => '198.51.100.10', 'user_agent' => $humanUa, 'value' => 4.99, 'timestamp' => $now + 40]);
$p1 = $analytics->trackEvent('purchase', [
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'value' => 4.99,
    'currency' => 'USD',
    'dedupe_key' => 'order:ORD-1001',
    'timestamp' => $now + 55,
]);
$pDup = $analytics->trackEvent('purchase', [
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'value' => 4.99,
    'dedupe_key' => 'order:ORD-1001',
    'timestamp' => $now + 56,
]);
assertTrue($p1['tracked'] === true && $pDup['tracked'] === false, 'Duplicate purchase dedupe_key must not double-count revenue');

// 3. Second visitor from Perplexity (mobile bounce)
$analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/',
    'referrer' => 'https://www.perplexity.ai/search/best-embroidery',
    'ip' => '203.0.113.77',
    'user_agent' => $mobileUa,
    'country' => 'GB',
    'timestamp' => $now + 10,
]);

// 4. Historical data 45 days ago -> verify roll-up moves raw rows into daily_* without losing stats
$oldTs = $now - (45 * 86400);
$oldDay = gmdate('Y-m-d', $oldTs);
$analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/category/anime',
    'referrer' => 'https://www.google.com/',
    'ip' => '192.0.2.55',
    'user_agent' => $humanUa,
    'country' => 'ES',
    'timestamp' => $oldTs,
]);

$maint = $analytics->runMaintenance(30);
assertTrue($maint['rolled_days'] === 1 && $maint['pruned_sessions'] === 1, 'Maintenance must roll up and prune expired day');

// Verify reports across rolled-up + today window
$dash = $analytics->getFullDashboard($oldDay, $today);
$ov = $dash['overview']['current'];
assertTrue($ov['unique_visitors'] === 3, 'Total unique visitors across rolled-up + today must be 3, got ' . $ov['unique_visitors']);
assertTrue($ov['sessions'] === 3, 'Total sessions must be 3');
assertTrue($ov['pageviews'] === 4, 'Total pageviews must be 4');
assertTrue($ov['conversions'] === 1 && abs($ov['revenue'] - 4.99) < 0.01, 'Revenue attribution must be 4.99');

// Verify ChatGPT attribution & AI crawlers present
$sources = array_column($dash['acquisition']['sources'], null, 'source');
assertTrue(isset($sources['ChatGPT']) && $sources['ChatGPT']['conversions'] === 1 && abs($sources['ChatGPT']['revenue'] - 4.99) < 0.01, 'ChatGPT conversion attribution must work');
assertTrue(isset($sources['Perplexity']) && isset($sources['Google']), 'Perplexity and Google sources must be present');
assertTrue(count($dash['acquisition']['ai_crawlers']) === 1 && $dash['acquisition']['ai_crawlers'][0]['bot_name'] === 'OpenAI SearchBot', 'AI crawler counter must be recorded');

// Verify CSV export works
$csv = $analytics->reports()->exportCsv('sources', $oldDay, $today);
assertTrue(str_contains($csv, 'ChatGPT') && str_contains($csv, 'Perplexity'), 'CSV export must contain ChatGPT and Perplexity rows');

// Cleanup temp SQLite files
foreach ([$tmpDb, $tmpDb . '-wal', $tmpDb . '-shm'] as $f) {
    if (is_file($f)) {
        @unlink($f);
    }
}

echo "ALL MEDEL ANALYTICS SDK TESTS PASSED!\n";
