<?php
// API - POST /backend/api/dispatch/decline.php   body: {"offer_id": 3}
// Answers {success:true, next} – next = the offer sent to the next-nearest courier (or null).
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$service   = new DispatchService();
$courierId = currentCourierId($service);
$offerId   = offerIdFromBody();

handle('decline', function () use ($service, $courierId, $offerId) {
    $service->processQueue();
    $next = $service->decline($offerId, $courierId);
    return ['next' => $next === null ? null : ['order_id' => $next['order_id'], 'courier' => $next['name']]];
});
