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

// 1. Server-side AI bot hook must ignore human UA without touching SQLite
$humanHook = $analytics->trackServerBotIfApplicable([
    'HTTP_USER_AGENT' => $humanUa,
    'REQUEST_URI' => '/',
]);
assertTrue($humanHook === null && !is_file($tmpDb), 'Human request must not trigger server bot hook or open SQLite');

// Real AI crawler hitting HTML directly without executing JS
$aiHook = $analytics->trackServerBotIfApplicable([
    'HTTP_USER_AGENT' => 'Mozilla/5.0 AppleWebKit/537.36 (compatible; GPTBot/1.2; +https://openai.com/gptbot)',
    'REQUEST_URI' => '/product/anime-embroidery',
]);
assertTrue($aiHook === 'GPTBot', 'GPTBot server hit must be recorded cleanly');

// Also OAI-SearchBot via pageview filter
$botRes = $analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/',
    'ip' => '66.249.66.1',
    'user_agent' => 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)',
    'timestamp' => $now,
]);
assertTrue($botRes['tracked'] === false && $botRes['reason'] === 'bot', 'OAI-SearchBot must be excluded from human visits');
assertTrue($botRes['ai_crawler'] === 'OpenAI SearchBot', 'OAI-SearchBot crawler must be identified');

// 2. Non-repeating visitor across pages from ChatGPT + rapid double-fire dedupe
$pv1 = $analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/catalog?utm_source=chatgpt.com',
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'country' => 'US',
    'timestamp' => $now,
]);
assertTrue($pv1['tracked'] === true, 'First ChatGPT visit must track');
assertTrue($pv1['source'] === 'ChatGPT' && $pv1['channel'] === 'AI Search', 'ChatGPT UTM must map to AI Search');

$dup = $analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/catalog?utm_source=chatgpt.com',
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'timestamp' => $now + 1,
]);
assertTrue($dup['tracked'] === false && $dup['reason'] === 'deduplicated', 'Double-fire within 2s must deduplicate');

$pv2 = $analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/product/test-design',
    'referrer' => 'https://embroidery.medel.es/catalog',
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'country' => 'US',
    'timestamp' => $now + 15,
]);
assertTrue($pv2['tracked'] === true && $pv2['session_id'] === $pv1['session_id'], 'Same visitor must stay in single session');

$hb = $analytics->trackHeartbeat([
    'ip' => '198.51.100.10',
    'user_agent' => $humanUa,
    'engaged_seconds' => 42,
    'scroll_depth' => 85,
    'timestamp' => $now + 57,
]);
assertTrue($hb === true, 'Heartbeat must update active session');

// Attribution context captured at checkout, then re-injected from a Stripe Webhook IP (different IP/UA!)
$ctx = $analytics->getAttributionContext([
    'REMOTE_ADDR' => '198.51.100.10',
    'HTTP_USER_AGENT' => $humanUa,
]);
assertTrue($ctx['source'] === 'ChatGPT' && $ctx['session_id'] === $pv1['session_id'], 'Attribution context must resolve ChatGPT session');

$analytics->trackEvent('view_item', ['ip' => '198.51.100.10', 'user_agent' => $humanUa, 'value' => 4.99, 'timestamp' => $now + 20]);
$analytics->trackEvent('add_to_cart', ['ip' => '198.51.100.10', 'user_agent' => $humanUa, 'value' => 4.99, 'timestamp' => $now + 30]);
$analytics->trackEvent('begin_checkout', ['ip' => '198.51.100.10', 'user_agent' => $humanUa, 'value' => 4.99, 'timestamp' => $now + 40]);

// Simulate server-side Stripe webhook coming from 54.187.205.235 (Stripe IP) re-injecting saved context
$p1 = $analytics->trackEvent('purchase', [
    'ip' => '54.187.205.235',
    'user_agent' => 'Stripe/1.0 (+https://stripe.com/docs/webhooks)',
    'server_side' => true,
    'visitor_hash' => $ctx['visitor_hash'],
    'session_id' => $ctx['session_id'],
    'source' => $ctx['source'],
    'channel' => $ctx['channel'],
    'value' => 4.99,
    'currency' => 'USD',
    'dedupe_key' => 'order:ORD-1001',
    'timestamp' => $now + 55,
]);
$pDup = $analytics->trackEvent('purchase', [
    'server_side' => true,
    'visitor_hash' => $ctx['visitor_hash'],
    'session_id' => $ctx['session_id'],
    'value' => 4.99,
    'dedupe_key' => 'order:ORD-1001',
    'timestamp' => $now + 56,
]);
assertTrue($p1['tracked'] === true && $p1['source'] === 'ChatGPT' && $pDup['tracked'] === false, 'Webhook purchase must attribute to ChatGPT & deduplicate');

// 3. Second visitor from Perplexity
$analytics->trackPageView([
    'url' => 'https://embroidery.medel.es/',
    'referrer' => 'https://www.perplexity.ai/search/best-embroidery',
    'ip' => '203.0.113.77',
    'user_agent' => $mobileUa,
    'country' => 'GB',
    'timestamp' => $now + 10,
]);

// 4. Historical data 45 days ago -> verify roll-up + lock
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

$dash = $analytics->getFullDashboard($oldDay, $today);
$ov = $dash['overview']['current'];
assertTrue($ov['unique_visitors'] === 3, 'Total unique visitors across rolled-up + today must be 3, got ' . $ov['unique_visitors']);
assertTrue($ov['sessions'] === 3, 'Total sessions must be 3');
assertTrue($ov['pageviews'] === 4, 'Total pageviews must be 4');
assertTrue($ov['conversions'] === 1 && abs($ov['revenue'] - 4.99) < 0.01, 'Revenue attribution must be 4.99');
assertTrue($dash['geo_tech']['geo_header_detected'] === true, 'Geo header detected flag must be true');

$sources = array_column($dash['acquisition']['sources'], null, 'source');
assertTrue(isset($sources['ChatGPT']) && $sources['ChatGPT']['conversions'] === 1 && abs($sources['ChatGPT']['revenue'] - 4.99) < 0.01, 'ChatGPT webhook conversion attribution must work');
assertTrue(isset($sources['Perplexity']) && isset($sources['Google']), 'Perplexity and Google sources must be present');

$bots = array_column($dash['acquisition']['ai_crawlers'], null, 'bot_name');
assertTrue(isset($bots['GPTBot']) && $bots['GPTBot']['last_path'] === '/product/anime-embroidery', 'Server AI bot last_path must be stored');
assertTrue(isset($bots['OpenAI SearchBot']), 'OAI-SearchBot must be recorded');

// 5. Optional Cookie Mode cross-day retention test
$cookieDb = sys_get_temp_dir() . '/medel_analytics_cookie_' . bin2hex(random_bytes(4)) . '.sqlite';
$cookieAnalytics = new MedelAnalytics([
    'db_path' => $cookieDb,
    'secret_salt' => 'cookie-test-salt',
    'site_host' => 'embroidery.medel.es',
    'tracking_mode' => 'cookie',
    'auto_rollup_probability' => 0,
]);
$token = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$cDay1 = $cookieAnalytics->trackPageView(['url' => '/', 'user_agent' => $humanUa, 'timestamp' => $now - 86400], null, ['_medel_vid' => $token]);
$cDay2 = $cookieAnalytics->trackPageView(['url' => '/catalog', 'user_agent' => $humanUa, 'timestamp' => $now], null, ['_medel_vid' => $token]);
assertTrue($cDay1['visitor_hash'] === $cDay2['visitor_hash'], 'Cookie mode must keep consistent visitor_hash across multiple days');

foreach ([$tmpDb, $tmpDb . '-wal', $tmpDb . '-shm', $tmpDb . '.maintenance.lock', $cookieDb, $cookieDb . '-wal', $cookieDb . '-shm', $cookieDb . '.maintenance.lock'] as $f) {
    if (is_file($f)) {
        @unlink($f);
    }
}

echo "ALL MEDEL ANALYTICS SDK TESTS PASSED!\n";
