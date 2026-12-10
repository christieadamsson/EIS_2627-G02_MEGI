<?php
// API - MockGateway sends the client's browser here after checkout (return_url).
// The query string is NOT trusted: PaymentService asks the gateway itself whether the payment succeeded.
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/PaymentService.php';

require_once __DIR__ . '/../_session.php';   // same session cookie settings as the login (spec §3)

$piId = $_GET['payment_intent'] ?? $_GET['payment_id'] ?? $_GET['id'] ?? $_SESSION['last_payment_intent'] ?? null;

$clientPage = APP_URL . '/frontend/html/2_client.html';
$paid    = false;
$orderId = null;
$type    = null;

if (is_string($piId) && preg_match('/^pi_[A-Za-z0-9]+$/', $piId)) {
    $service = new PaymentService();
    try {
        $orderId = $service->orderIdForPayment($piId);
        $type    = $service->typeOfPayment($piId);
        $paid    = $orderId !== null && $service->confirmPayment($piId);
    } catch (Throwable $e) {
        error_log('payments/return: ' . $e->getMessage());
    }
}
unset($_SESSION['last_payment_intent']);

$query = ['paid' => $paid ? 1 : 0];
if ($orderId !== null) {
    $query['order'] = $orderId;
}
if ($type === PaymentService::TYPE_RTO) {
    $query['type'] = 'rto';   // WP4: the client page shows "parcel released" instead of "offered to a courier"
}
header('Location: ' . $clientPage . '?' . http_build_query($query), true, 303);
exit;
