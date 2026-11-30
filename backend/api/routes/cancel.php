<?php
// API - POST /backend/api/routes/cancel.php   body: {"order_id": 5}
// A delivery that cannot be made: the order returns to the dispatch queue as a new attempt.
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$orderId = intField(readJsonBody(), 'order_id');
handle(fn(RouteService $routes, int $courierId) => $routes->cancelOrder($courierId, $orderId));
