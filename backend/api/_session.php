<?php
// Shared by every API folder (orders, payments, dispatch, routes, rto, admin): who is logged in.
// Spec §3 Single Sign-In: the PHP session created by backend/api/auth/login.php is the ONLY way
// to say who you are. AuthService checks the account again in the database on every request,
// so a disabled account loses access at once, and checks the role (a client cannot use courier APIs).
// Load config/config.php before this file.
require_once __DIR__ . '/../services/AuthService.php';

AuthService::startSession();

/** The logged-in user's id if their role is $role; otherwise answers 401 (not logged in) / 403 (wrong role) and stops. */
function sessionUserId(string $role): int
{
    try {
        return (new AuthService())->requireRole([$role])['user_id'];
    } catch (AuthException $e) {
        http_response_code($e->getHttpCode());
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}
