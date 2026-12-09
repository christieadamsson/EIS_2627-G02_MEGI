<?php
// API - GET  /backend/api/profile/me.php   the logged-in user's own account
require_once __DIR__ . '/../../controllers/AccountController.php';

(new AccountController())->me();
