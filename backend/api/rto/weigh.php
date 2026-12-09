<?php
// API - POST /backend/api/rto/weigh.php   (courier)   body: {"order_id": 9, "measured_kg": 3.2}
// The courier enters the real weight at pickup (order 'Initiated' or 'In Progress').
// Answers {success:true, data:{order_id, outcome:"OK"|"RTO", declared_kg, measured_kg, fee?:{weight_fee,
//          distance_fee, total_fee, distance_km, chargeable_before, chargeable_after, ...}}}
// "RTO": the order is now 'RTO Hold' and left the route - the courier must not deliver it.
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$body = readJsonBody();
$orderId = intField($body, 'order_id');
$measured = $body['measured_kg'] ?? null;
handle('courier', fn(RtoService $rto, int $courierId) => $rto->weigh($courierId, $orderId, $measured));
