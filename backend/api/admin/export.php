<?php
// API - GET /backend/api/admin/export.php?table=users|staff|vehicles|orders     (admin only)
//       add &template=1 for an empty file with just the columns an import needs.
// Answers a .csv download (UTF-8), or JSON {success:false, error} if something is wrong.
// Header (until login exists): X-Demo-User: admin
require_once __DIR__ . '/_common.php';

requireMethod('GET');
currentAdminId();
$service = new CsvService();
$table = tableParam();

try {
    $file = isset($_GET['template']) ? $service->template($table) : $service->export($table);
} catch (CsvException $e) {
    respond($e->getHttpCode(), ['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('admin/export: ' . $e->getMessage());
    respond(500, ['success' => false, 'error' => 'Internal error']);
}
sendCsv($file);
