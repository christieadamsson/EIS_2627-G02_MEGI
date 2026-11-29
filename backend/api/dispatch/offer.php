<?php
// API - GET /backend/api/dispatch/offer.php
// The courier page asks this every few seconds. Answers
//   {success:true, offer:{offer_id, order_id, seconds_left, window, distance_km, product, pickup, dropoff}}
// or {success:true, offer:null} when there is no proposal right now.
// First runs the dispatch queue (expire old offers, send new ones) – there is no cron on MAMP.
require_once __DIR__ . '/_common.php';

requireMethod('GET');
$service   = new DispatchService();
$courierId = currentCourierId($service);

handle('offer', function () use ($service, $courierId) {
    $service->processQueue();
    return ['offer' => $service->currentOffer($courierId)];
});
