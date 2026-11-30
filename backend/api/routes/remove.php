<?php
// API - POST /backend/api/routes/remove.php   body: {"order_id": 9}
// Takes an order out of the planned route; it goes back to the dispatch queue.
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$orderId = intField(readJsonBody(), 'order_id');
handle(fn(RouteService $routes, int $courierId) => $routes->removeOrder($courierId, $orderId));
