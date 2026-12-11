<?php
// API - POST /backend/api/vehicles/register.php   courier only (session)
// body: {"plate", "model", "type": Bike|Moto|Van|Truck, "insurance": "YYYY-MM-DD", "inspection": "YYYY-MM-DD", "certificate": "file name"}
// The new vehicle is 'Pending' until staff approves it. Capacity comes from its type (WP2).
require_once __DIR__ . '/../../controllers/VehicleController.php';

(new VehicleController())->register();
