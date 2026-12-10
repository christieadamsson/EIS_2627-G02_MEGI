<?php
// Shared by the WP3 dispatch endpoints: JSON answers, "who is the courier", error handling.
// Thin layer: no rules and no SQL here (those are in DispatchService / DispatchRepository).
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/DispatchService.php';

require_once __DIR__ . '/../_session.php';   // who is logged in (PHP session only, spec §3)
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');   // the countdown must never come from a cache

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

/** The logged-in courier's user id (401 if nobody is logged in, 403 for another role). */
function currentCourierId(): int
{
    return sessionUserId('courier');
}

/** offer_id from the JSON body, as a positive integer. */
function offerIdFromBody(): int
{
    $input = json_decode(file_get_contents('php://input'), true);
    $offerId = filter_var($input['offer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($offerId === false) {
        respond(400, ['success' => false, 'error' => 'offer_id must be a positive integer']);
    }
    return $offerId;
}

/** Runs the endpoint and turns errors into JSON (same pattern as api/payments). */
function handle(string $name, callable $work): never
{
    try {
        respond(200, ['success' => true] + $work());
    } catch (DispatchException $e) {
        respond($e->getHttpCode(), ['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('dispatch/' . $name . ': ' . $e->getMessage());
        respond(500, ['success' => false, 'error' => 'Internal error']);
    }
}
