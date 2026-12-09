<?php
// API - GET /backend/api/auth/me.php   -> {success, user} or 401 when not logged in
require_once __DIR__ . '/../../controllers/AuthController.php';

(new AuthController())->me();
