<?php
// API - GET /backend/api/orders/mine.php      Header (until login exists): X-Demo-User: client
// Answers {success:true, orders:[{order_id, status, price, can_pay, recipient, address, product{..}, origin, destination,
//          courier, created_at, accepted_at, picked_up_at, completed_at}, ...]} - newest first,
// only the logged-in client's own orders. can_pay = true -> show the WP1 Pay button.
// WP4: "rto" = the latest re-weighting hold of each order (why it is on hold, the fee, can_pay / can_return).
require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/../../services/RtoService.php';

requireMethod('GET');
$service  = new OrderService();
$clientId = currentClientId($service);

handle('mine', fn () => [
    'orders' => $service->ordersForClient($clientId),
    'rto'    => (new RtoService())->clientView($clientId),
]);
