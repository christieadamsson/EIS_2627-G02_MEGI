<?php
// API - POST /backend/api/routes/complete.php   body: {"order_id": 5, "pod_type": "Signature"}
//                                              or {"order_id": 5, "pod_type": "Photo", "pod_file": "door.jpg"}
// Delivers an order of the running route with its proof of delivery. The route closes after the last order.
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$data    = readJsonBody();
$orderId = intField($data, 'order_id');
$podType = is_string($data['pod_type'] ?? null) ? $data['pod_type'] : '';
$podFile = is_string($data['pod_file'] ?? null) ? $data['pod_file'] : null;
handle(fn(RouteService $routes, int $courierId) => $routes->completeOrder($courierId, $orderId, $podType, $podFile));
