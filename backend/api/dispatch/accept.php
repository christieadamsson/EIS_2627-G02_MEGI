<?php
// API - POST /backend/api/dispatch/accept.php   body: {"offer_id": 3}
// Answers {success:true, order_id} – the order is now this courier's ('Initiated'),
// or {success:false, error} e.g. when the 60 seconds are over (409).
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$service   = new DispatchService();
$courierId = currentCourierId($service);
$offerId   = offerIdFromBody();

handle('accept', function () use ($service, $courierId, $offerId) {
    $service->processQueue();   // an offer that just expired must not be accepted
    return ['order_id' => $service->accept($offerId, $courierId)];
});
