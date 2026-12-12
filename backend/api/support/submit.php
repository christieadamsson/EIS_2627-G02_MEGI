<?php
// API - POST /backend/api/support/submit.php   NO login (customer service form, 7_customerservice.html)
// body: {"name", "email", "tracking": "RR-1042" or "", "message"}  ->  {success, request:{request_id, created_at}}
require_once __DIR__ . '/../../controllers/SupportController.php';

(new SupportController())->submit();
