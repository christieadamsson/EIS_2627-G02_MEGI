<?php
// API - POST /backend/api/payments/create.php   body: {"order_id": 8}
//      WP4 re-weighting fee: {"order_id": 16, "type": "rto_adjustment"} (the amount comes from the database)
// Header (until login exists): X-Demo-User: client
// Answers {success:true, url} (send the browser to url) or {success:false, error}.
// Thin layer: reads the request, calls PaymentService, writes JSON. No rules, no SQL.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/PaymentService.php';

session_start();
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

/**
 * The logged-in client's user id.
 * TEMPORARY until the backend login exists (same as WP2/WP3): the client page sends its demo
 * username in the X-Demo-User header (or ?as=username on the test page), e.g. "client" = Carla.
 * TODO(login): remove the fallback and use $_SESSION['user_id'] only.
 */
function currentClientId(PaymentService $service): int
{
    if (isset($_SESSION['user_id'])) {
        return (int) $_SESSION['user_id'];
    }
    $username = $_SERVER['HTTP_X_DEMO_USER'] ?? $_GET['as'] ?? '';
    $id = is_string($username) && $username !== '' ? $service->clientIdForUsername($username) : null;
    if ($id === null) {
        respond(401, ['success' => false, 'error' => 'Log in as an active client first']);
    }
    return $id;
}

try {
    $clientId = currentClientId($service);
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
