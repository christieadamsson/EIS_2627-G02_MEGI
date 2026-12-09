<?php
// API - POST /backend/api/profile/password.php   {"current", "next"}
require_once __DIR__ . '/../../controllers/AccountController.php';

(new AccountController())->changePassword();
