<?php
// API - POST /backend/api/pricing/update.php   ADMIN only (logged-in session - no demo header)
// body: {"fee_base": 2.50, "rate_km": 0.40, "rate_kg": 0.30}
// Answers {success:true, pricing:{fee_base, rate_km, rate_kg, updated_at, updated_by}}
//      or {success:false, error, field?}   (400 wrong value, 401 not logged in, 403 not an admin)
// New prices apply to NEW orders only - existing orders keep the price they were created with.
require_once __DIR__ . '/_common.php';

requireMethod('POST');

// Only the session counts here: changing prices is too important for the temporary X-Demo-User header.
if (!isset($_SESSION['user_id'])) {
    respond(401, ['success' => false, 'error' => 'Log in as an admin first']);
}
// JSON only: also blocks simple cross-site form posts
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    respond(415, ['success' => false, 'error' => 'Send the request as JSON (Content-Type: application/json)']);
}
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    respond(400, ['success' => false, 'error' => 'The request body is not valid JSON']);
}

$adminId = (int) $_SESSION['user_id'];
handle('update', fn (PricingService $pricing) => $pricing->updateRates($adminId, $input));
