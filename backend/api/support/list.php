<?php
// API - GET /backend/api/support/list.php   staff only - every customer request, open ones first
require_once __DIR__ . '/../../controllers/SupportController.php';

(new SupportController())->list();
