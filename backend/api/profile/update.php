<?php
// API - POST /backend/api/profile/update.php   {"name", "username", "email", "phone", "nif", "citizen_card"}
require_once __DIR__ . '/../../controllers/AccountController.php';

(new AccountController())->updateMe();
