<?php
// Shared by the pricing endpoints (spec §5): JSON answers and error handling.
// Thin layer: no rules and no SQL here (PricingService / PricingRepository).
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/PricingService.php';

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

function requireMethod(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header('Allow: ' . $method);
        respond(405, ['success' => false, 'error' => 'Use ' . $method]);
    }
}

/** Runs the endpoint and turns errors into JSON. */
function handle(string $name, callable $work): never
{
    try {
        respond(200, ['success' => true, 'pricing' => $work(new PricingService())]);
    } catch (PricingException $e) {
        $body = ['success' => false, 'error' => $e->getMessage()];
        if ($e->getField() !== '') {
            $body['field'] = $e->getField();
        }
        respond($e->getHttpCode(), $body);
    } catch (Throwable $e) {
        error_log('pricing/' . $name . ': ' . $e->getMessage());
        respond(500, ['success' => false, 'error' => 'Internal error']);
    }
}
