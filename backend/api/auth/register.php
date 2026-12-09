<?php
// API - POST /backend/api/auth/register.php   {"name","username","email","phone","nif","citizen_card","role","password"} -> {success, user, needs_approval}
require_once __DIR__ . '/../../controllers/AuthController.php';

(new AuthController())->register();
