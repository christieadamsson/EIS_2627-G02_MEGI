<?php
// Shared by the client order endpoints: JSON answers, "who is the client", error handling.
// Thin layer: no rules and no SQL here (those are in OrderService / OrderRepository).
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/OrderService.php';

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body);
    exit;
}

function requireMethod(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header('Allow: ' . $method);
        respond(405, ['success' => false, 'error' => 'Use ' . $method]);
    }
}

/**
 * The logged-in client's user id.
 * TEMPORARY until the backend login exists (same as WP1 payments, WP2, WP3): the client page sends
 * its demo username in the X-Demo-User header (or ?as=username), e.g. "client" = Carla.
 * TODO(login): remove the fallback and use $_SESSION['user_id'] only.
 */
function currentClientId(OrderService $service): int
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

/** Runs the endpoint and turns errors into JSON. A form error also says which field ("field"). */
function handle(string $name, callable $work): never
{
    try {
        respond(200, ['success' => true] + $work());
    } catch (OrderException $e) {
        $body = ['success' => false, 'error' => $e->getMessage()];
        if ($e->getField() !== null) {
            $body['field'] = $e->getField();
        }
        respond($e->getHttpCode(), $body);
    } catch (Throwable $e) {
        error_log('orders/' . $name . ': ' . $e->getMessage());
        respond(500, ['success' => false, 'error' => 'Internal error']);
    }
}
