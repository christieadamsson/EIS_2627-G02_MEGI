<?php
// API - GET  /backend/api/accounts/list.php?role=staff|courier|client   (admin: staff; staff: couriers, clients, proposed staff)
require_once __DIR__ . '/../../controllers/AccountController.php';

(new AccountController())->list();
