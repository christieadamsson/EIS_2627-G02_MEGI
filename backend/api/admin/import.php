<?php
// API - POST /backend/api/admin/import.php     (admin only, multipart/form-data)
//   fields: table = users | staff | vehicles | orders,  file = the .csv file
// Answers {success:true, table, imported: n}
//      or {success:false, error, errors: ["Line 4: email ... is not valid", ...]} - then NOTHING was saved.
// Header (until login exists): X-Demo-User: admin
require_once __DIR__ . '/_common.php';

requireMethod('POST');
$adminId = currentAdminId();
$service = new CsvService();
$table = tableParam();

$upload = $_FILES['file'] ?? null;
if (!is_array($upload) || !isset($upload['error']) || is_array($upload['error'])) {
    respond(400, ['success' => false, 'error' => 'Choose one .csv file']);
}
if ($upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE) {
    respond(413, ['success' => false, 'error' => 'The file is too big (max. 1 MB)']);
}
if ($upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
    respond(400, ['success' => false, 'error' => 'The file could not be uploaded - please try again']);
}
if (strtolower(pathinfo((string) $upload['name'], PATHINFO_EXTENSION)) !== 'csv') {
    respond(400, ['success' => false, 'error' => 'Only .csv files can be imported']);
}

// Hashing passwords and asking OSRM for order distances takes a moment per row
set_time_limit(120);

handle('import', fn () => $service->import($table, $upload['tmp_name'], (int) $upload['size'], $adminId));
