<?php
// API - POST /backend/api/accounts/create_staff.php   {"name", "username", "email", "phone", "nif", "citizen_card", "password"}  admin: active, staff: proposed (pending)
require_once __DIR__ . '/../../controllers/AccountController.php';

(new AccountController())->createStaff();
