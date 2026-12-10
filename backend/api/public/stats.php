<?php
// API - GET /backend/api/public/stats.php      NO login needed (spec §3: "Unregistered users can view
// some data publicly"). Used by the homepage (frontend/js/homepage.js).
// Answers {success:true, stats:{routes_today:{created, completed}, couriers, vehicles:{total, by_type:[{type,total}]}}}
// Only totals: no names, no orders, no money. Rules: StatsService::publicSummary()  SQL: StatsRepository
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
    echo json_encode(['success' => true, 'stats' => (new StatsService())->publicSummary()]);
} catch (Throwable $e) {
    error_log('public/stats: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Internal error']);
}
