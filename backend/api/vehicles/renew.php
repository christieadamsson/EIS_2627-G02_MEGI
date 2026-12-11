<?php
// API - POST /backend/api/vehicles/renew.php   courier only (session), own vehicle
// body: {"vehicle_id", "insurance": "YYYY-MM-DD", "inspection": "YYYY-MM-DD", "certificate": "file name"}
// New documents send the vehicle back to 'Pending' for staff. Refused while the vehicle is on a started route.
require_once __DIR__ . '/../../controllers/VehicleController.php';

(new VehicleController())->renew();
