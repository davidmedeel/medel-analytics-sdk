<?php
require_once __DIR__ . '/../autoload.php';

use Medel\Analytics\MedelAnalytics;

// Protect this endpoint with your admin authentication before exposing in production
$analytics = new MedelAnalytics([
    'db_path' => __DIR__ . '/../storage/analytics.sqlite',
    'secret_salt' => 'replace-with-strong-random-salt',
    'timezone' => 'Europe/Madrid',
]);

$from = $_GET['from'] ?? date('Y-m-d', strtotime('-29 days'));
$to = $_GET['to'] ?? date('Y-m-d');

if (($_GET['export'] ?? '') === 'csv') {
    $dataset = $_GET['dataset'] ?? 'overview';
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"analytics-{$dataset}.csv\"");
    echo $analytics->reports()->exportCsv($dataset, $from, $to);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($analytics->getFullDashboard($from, $to), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
