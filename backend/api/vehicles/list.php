<?php
// API - GET  /backend/api/vehicles/list.php   staff: every vehicle with document states
require_once __DIR__ . '/../../controllers/VehicleController.php';

(new VehicleController())->list();
