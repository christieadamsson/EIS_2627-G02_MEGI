<?php
// API - POST /backend/api/accounts/update.php   {"user_id", "name", "email", "phone", "nif", "citizen_card"}
require_once __DIR__ . '/../../controllers/AccountController.php';

(new AccountController())->update();
