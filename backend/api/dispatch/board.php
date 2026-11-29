<?php
// API - GET /backend/api/dispatch/board.php
// Shared list for all couriers: every open order and who has it
//   state = Waiting | Offered (courier, seconds_left) | Accepted | On the road
require_once __DIR__ . '/_common.php';

requireMethod('GET');
$service = new DispatchService();
currentCourierId($service);   // couriers only

handle('board', function () use ($service) {
    $service->processQueue();
    return ['orders' => $service->board()];
});
