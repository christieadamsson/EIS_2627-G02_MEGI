<?php
// Shared by the client order endpoints: JSON answers, "who is the client", error handling.
// Thin layer: no rules and no SQL here (those are in OrderService / OrderRepository).
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/OrderService.php';

require_once __DIR__ . '/../_session.php';   // who is logged in (PHP session only, spec §3)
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

/** The logged-in client's user id (401 if nobody is logged in, 403 for another role). */
function currentClientId(): int
{
    return sessionUserId('client');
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
