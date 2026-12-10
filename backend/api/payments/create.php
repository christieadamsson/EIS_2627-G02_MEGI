<?php
// API - POST /backend/api/payments/create.php   body: {"order_id": 8}
//      WP4 re-weighting fee: {"order_id": 16, "type": "rto_adjustment"} (the amount comes from the database)
// Only the logged-in client (PHP session).
// Answers {success:true, url} (send the browser to url) or {success:false, error}.
// Thin layer: reads the request, calls PaymentService, writes JSON. No rules, no SQL.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/PaymentService.php';

require_once __DIR__ . '/../_session.php';   // who is logged in (PHP session only, spec §3)
header('Content-Type: application/json; charset=utf-8');

function respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['success' => false, 'error' => 'Use POST']);
}

$service = new PaymentService();

/** The logged-in client's user id (401 if nobody is logged in, 403 for another role). */
function currentClientId(): int
{
    return sessionUserId('client');
}

try {
    $clientId = currentClientId();
} catch (Throwable $e) {
    error_log('payments/create: ' . $e->getMessage());
    respond(500, ['success' => false, 'error' => 'Internal error']);
}

$input  = json_decode(file_get_contents('php://input'), true);
$orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($orderId === false) {
    respond(400, ['success' => false, 'error' => 'order_id must be a positive integer']);
}

// 'order' (default, WP1) or 'rto_adjustment' (WP4)
$type = $input['type'] ?? PaymentService::TYPE_ORDER;
if (!in_array($type, [PaymentService::TYPE_ORDER, PaymentService::TYPE_RTO], true)) {
    respond(400, ['success' => false, 'error' => 'type must be "order" or "rto_adjustment"']);
}

try {
    $url = $service->startPayment($orderId, $clientId, $type);
    respond(200, ['success' => true, 'url' => $url]);
} catch (PaymentException $e) {
    respond($e->getHttpCode(), ['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('payments/create: ' . $e->getMessage());
    respond(500, ['success' => false, 'error' => 'Internal error']);
}
