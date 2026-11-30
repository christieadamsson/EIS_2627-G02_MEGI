<?php
// API - POST /backend/api/routes/add.php   body: {"order_ids": [6, 9]}
// Pools one or more orders into the courier's route. The backend checks the cumulative weight and volume
// against the vehicle type: all orders are added, or none (answer 422 with the reason).
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$data = readJsonBody();
if (!isset($data['order_ids']) || !is_array($data['order_ids'])) {
    respond(400, ['success' => false, 'error' => 'order_ids must be a list of order ids']);
}
handle(fn(RouteService $routes, int $courierId) => $routes->addOrders($courierId, $data['order_ids']));
