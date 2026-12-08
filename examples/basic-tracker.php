<?php
require_once __DIR__ . '/../autoload.php';

use Medel\Analytics\MedelAnalytics;

$analytics = new MedelAnalytics([
    'db_path' => __DIR__ . '/demo.sqlite',
    'secret_salt' => 'replace-with-strong-random-salt',
    'site_host' => 'example.com',
    'timezone' => 'UTC',
]);

$result = $analytics->trackPageView([
    'url' => 'https://example.com/products/embroidery-pack?utm_source=chatgpt.com',
    'title' => 'Embroidery Pack',
    'ip' => '203.0.113.42',
    'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/124.0.0.0 Safari/537.36',
]);

echo json_encode($result, JSON_PRETTY_PRINT) . PHP_EOL;
