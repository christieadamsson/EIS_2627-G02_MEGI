<?php
// API - POST /backend/api/auth/login.php   {"email","password"} -> {success, user:{user_id,name,username,email,role,status}}
require_once __DIR__ . '/../../controllers/AuthController.php';

(new AuthController())->login();
