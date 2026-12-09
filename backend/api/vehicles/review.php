<?php
// API - POST /backend/api/vehicles/review.php   {"vehicle_id", "action": approve|reject}  staff only
require_once __DIR__ . '/../../controllers/VehicleController.php';

(new VehicleController())->review();
