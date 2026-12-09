<?php
// API - GET /backend/api/admin/csv_columns.php     (admin only)
// The columns each CSV import needs, so the admin page can show them:
//   {success:true, tables:{users:{required:[..], optional:[..]}, ...}, max_rows, max_order_rows}
require_once __DIR__ . '/_common.php';

requireMethod('GET');
currentAdminId();
$service = new CsvService();

handle('csv_columns', fn () => [
    'tables'         => $service->columnHelp(),
    'max_rows'       => CsvService::MAX_ROWS,
    'max_order_rows' => CsvService::MAX_ORDER_ROWS,
]);
