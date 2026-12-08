<?php
// API - POST /backend/api/orders/create.php      Header (until login exists): X-Demo-User: client
// Body: {"recipient_name": "Ana Silva", "delivery_address": "Rua de Santa Catarina 120, Porto",
//        "description": "Headphones", "category": "Electronics", "weight_kg": 3,
//        "length_cm": 40, "width_cm": 25, "height_cm": 20,
//        "origin": {"lat": 41.178, "lon": -8.598}, "destination": {"lat": 41.11, "lon": -8.63}}
// Answers {success:true, order_id, status:"Awaiting Payment", price, quote:{fee_base, distance_km,
//          distance_source, distance_charge, volumetric_kg, chargeable_kg, weight_charge, total, ...}}
// or {success:false, error, field?}. Next step for the client: pay with POST payments/create.php.
// Any price sent by the browser is ignored - the server calculates it (spec §5).
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$service  = new OrderService();
$clientId = currentClientId($service);

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    respond(400, ['success' => false, 'error' => 'Send the order as JSON']);
}

handle('create', fn () => $service->createOrder($clientId, $input));
