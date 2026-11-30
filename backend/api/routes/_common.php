<?php
// Shared by every WP2 route endpoint: JSON answers, request reading and the logged-in courier.
// Thin layer only - no business rules and no SQL here (those are in RouteService / RouteRepository).
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/RouteService.php';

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

/**
 * Reads the JSON body of a POST. Requiring "application/json" also blocks simple cross-site form posts.
 */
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
 * The logged-in courier's user id - the same rule as the WP3 dispatch endpoints.
 * TEMPORARY until the backend login exists: the courier page sends its demo username in the
 * X-Demo-User header (e.g. "courier" = Constantino), so WP2 and WP3 always act for the same courier.
 * TODO(login): remove the fallback and use $_SESSION['user_id'] only.
 */
function currentCourierId(RouteService $service): int
{
    if (isset($_SESSION['user_id'])) {
        return (int) $_SESSION['user_id'];
    }
    $username = $_SERVER['HTTP_X_DEMO_USER'] ?? '';
    $id = is_string($username) && $username !== '' ? $service->courierIdForUsername($username) : null;
    if ($id === null) {
        respond(401, ['success' => false, 'error' => 'Log in as an active courier first']);
    }
    return $id;
}

/** Runs the endpoint's work and turns the result or a business error into the JSON answer. */
function handle(callable $work): never
{
    try {
        $service = new RouteService();
        respond(200, ['success' => true, 'data' => $work($service, currentCourierId($service))]);
    } catch (RouteException $e) {
        respond($e->getHttpCode(), ['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('api/routes: ' . $e->getMessage());
        respond(500, ['success' => false, 'error' => 'Internal error']);
    }
}
