<?php
// API - POST /backend/api/rto/send_back.php   (client)   body: {"order_id": 16}
// Instead of paying the RTO fee, the client asks for the parcel back: 'RTO Hold' -> 'Returned'.
// (Paying goes through WP1: POST payments/create.php {"order_id": 16, "type": "rto_adjustment"})
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$orderId = intField(readJsonBody(), 'order_id');
handle('client', fn(RtoService $rto, int $clientId) => $rto->sendBack($clientId, $orderId));
