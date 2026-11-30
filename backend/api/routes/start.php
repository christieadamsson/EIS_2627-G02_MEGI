<?php
// API - POST /backend/api/routes/start.php   body: {}
// Starts the planned route (capacity is checked again against the active vehicle type).
require_once __DIR__ . '/_common.php';

requireMethod('POST');
readJsonBody();
handle(fn(RouteService $routes, int $courierId) => $routes->startRoute($courierId));
