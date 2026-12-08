<?php
require_once __DIR__ . '/../autoload.php';

use Medel\Analytics\MedelAnalytics;

$analytics = new MedelAnalytics([
    'db_path' => __DIR__ . '/../storage/analytics.sqlite',
    'secret_salt' => 'replace-with-strong-random-salt',
    'site_host' => $_SERVER['HTTP_HOST'] ?? 'localhost',
    'timezone' => 'Europe/Madrid',
    'retention_days' => 90,
]);

$analytics->handleHttpBeacon();
