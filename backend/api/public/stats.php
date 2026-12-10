<?php
// API - GET /backend/api/public/stats.php      (no login needed - spec §3)
// What unregistered visitors may see on the homepage, only aggregated numbers:
//   {success:true, stats:{routes_today, active_couriers, vehicles{total, by_type[{type,total}]}}}
// Rules: services/StatsService.php (publicStats)   SQL: repositories/StatsRepository.php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/StatsService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Use GET']);
    exit;
}

try {
    echo json_encode(['success' => true, 'stats' => (new StatsService())->publicStats()]);
} catch (Throwable $e) {
    error_log('public/stats: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Internal error']);
}
