<?php
// API - POST /backend/api/support/mark_handled.php   staff only   body: {"request_id": 3}
require_once __DIR__ . '/../../controllers/SupportController.php';

(new SupportController())->markHandled();
