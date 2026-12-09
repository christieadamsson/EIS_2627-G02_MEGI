<?php
// API - GET /backend/api/routes/state.php
// Everything the courier page shows: vehicles, active route (orders, load, ordered stops), available orders,
// and (WP4) "rto": orders on hold after re-weighting + the latest weighing of each of the courier's orders.
require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/../../services/RtoService.php';

requireMethod('GET');
handle(fn(RouteService $routes, int $courierId) =>
    $routes->getState($courierId) + ['rto' => (new RtoService())->courierView($courierId)]);
