<?php
// Shared by the admin endpoints: JSON answers, "who is the admin", error handling.
// Thin layer: no rules and no SQL here (those are in StatsService / CsvService and their repositories).
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../services/StatsService.php';
require_once __DIR__ . '/../../services/CsvService.php';

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');   // the dashboard must always show the current numbers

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
 * The logged-in admin's user id.
 * TEMPORARY until the backend login exists (same as WP1-WP4): the admin page sends its demo
 * username in the X-Demo-User header (or ?as=username), e.g. "admin" = António.
 * TODO(login): remove the fallback and use $_SESSION['user_id'] only.
 */
function currentAdminId(): int
{
    $service = new StatsService();
    if (isset($_SESSION['user_id'])) {
        $id = (int) $_SESSION['user_id'];
        if (!$service->isAdmin($id)) {
            respond(403, ['success' => false, 'error' => 'Only an active admin can do this']);
        }
        return $id;
    }
    $username = $_SERVER['HTTP_X_DEMO_USER'] ?? $_GET['as'] ?? '';
    $id = is_string($username) && $username !== '' ? $service->adminIdForUsername($username) : null;
    if ($id === null) {
        respond(401, ['success' => false, 'error' => 'Log in as an active admin first']);
    }
    return $id;
}

/** ?table=... or the form field "table" (users | staff | vehicles | orders). */
function tableParam(): string
{
    $table = $_GET['table'] ?? $_POST['table'] ?? '';
    return is_string($table) ? strtolower(trim($table)) : '';
}

/** Sends a CSV download: UTF-8 with the marker Excel needs to show accents (António) correctly. */
function sendCsv(array $file): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $file['columns'], ',', '"', '');
    foreach ($file['rows'] as $row) {
        fputcsv($out, $row, ',', '"', '');
    }
    fclose($out);
    exit;
}

/** Runs the endpoint and turns errors into JSON (same pattern as the other APIs). */
function handle(string $name, callable $work): never
{
    try {
        respond(200, ['success' => true] + $work());
    } catch (StatsException $e) {
        respond($e->getHttpCode(), ['success' => false, 'error' => $e->getMessage()]);
    } catch (CsvException $e) {
        respond($e->getHttpCode(), ['success' => false, 'error' => $e->getMessage(), 'errors' => $e->getErrors()]);
    } catch (Throwable $e) {
        error_log('admin/' . $name . ': ' . $e->getMessage());
        respond(500, ['success' => false, 'error' => 'Internal error']);
    }
}
