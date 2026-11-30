<?php
// API - POST /backend/api/routes/vehicle.php   body: {"vehicle_id": 2}
// Changes the courier's active vehicle. A planned route must still fit the new vehicle type.
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$vehicleId = intField(readJsonBody(), 'vehicle_id');
handle(fn(RouteService $routes, int $courierId) => $routes->setActiveVehicle($courierId, $vehicleId));
