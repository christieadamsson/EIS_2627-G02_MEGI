<?php
// API - POST /backend/api/accounts/action.php   {"user_id", "action": approve|reject|disable|enable|remove}
require_once __DIR__ . '/../../controllers/AccountController.php';

(new AccountController())->action();
