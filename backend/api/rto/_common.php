<?php
// Shared by the WP4 endpoints (re-weighting / Return to Origin): JSON answers, request reading,
// "who is calling". Thin layer only - no business rules and no SQL here (RtoService / RtoRepository).
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/RtoService.php';

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Only allows the given HTTP method. */
function requireMethod(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header('Allow: ' . $method);
        respond(405, ['success' => false, 'error' => 'Use ' . $method]);
    }
}

/** Reads the JSON body of a POST. Requiring "application/json" also blocks simple cross-site form posts. */
function readJsonBody(): array
{
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($type, 'application/json') !== 0) {
        respond(415, ['success' => false, 'error' => 'Send the request as JSON (Content-Type: application/json)']);
    }
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        respond(400, ['success' => false, 'error' => 'The request body is not valid JSON']);
    }
    return $data;
}

/** A positive integer field of the request body, or a 400 answer. */
function intField(array $data, string $name): int
{
    $value = filter_var($data[$name] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($value === false) {
        respond(400, ['success' => false, 'error' => $name . ' must be a positive integer']);
    }
    return $value;
}

/**
 * The logged-in user's id if they have this role ('courier' or 'client'), else a 401 answer.
 * TEMPORARY until the backend login exists (same as WP1/WP2/WP3): the page sends its demo username
 * in the X-Demo-User header. TODO(login): use $_SESSION['user_id'] only.
 */
function currentUserId(RtoService $service, string $role): int
{
    if (isset($_SESSION['user_id'])) {
        return (int) $_SESSION['user_id'];
    }
    $username = $_SERVER['HTTP_X_DEMO_USER'] ?? '';
    $id = null;
    if (is_string($username) && $username !== '') {
        $id = $role === 'courier' ? $service->courierIdForUsername($username) : $service->clientIdForUsername($username);
    }
    if ($id === null) {
        respond(401, ['success' => false, 'error' => 'Log in as an active ' . $role . ' first']);
    }
    return $id;
}

/** Runs the endpoint's work for a user with this role and turns the result or an error into JSON. */
function handle(string $role, callable $work): never
{
    try {
        $service = new RtoService();
        respond(200, ['success' => true, 'data' => $work($service, currentUserId($service, $role))]);
    } catch (RtoException $e) {
        respond($e->getHttpCode(), ['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('api/rto: ' . $e->getMessage());
        respond(500, ['success' => false, 'error' => 'Internal error']);
    }
}
