<?php
// API - GET /backend/api/routes/state.php
// Everything the courier page shows: vehicles, active route (orders, load, ordered stops), available orders.
require_once __DIR__ . '/_common.php';

requireMethod('GET');
handle(fn(RouteService $routes, int $courierId) => $routes->getState($courierId));
