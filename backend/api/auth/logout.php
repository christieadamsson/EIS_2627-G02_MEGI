<?php
// API - POST /backend/api/auth/logout.php   -> {success}
require_once __DIR__ . '/../../controllers/AuthController.php';

(new AuthController())->logout();
