<?php
// API - GET /backend/api/admin/stats.php      Header (until login exists): X-Demo-User: admin
// The admin analytics dashboard (spec §6), live from the database:
//   {success:true, stats:{orders{total, by_status}, people{role:{active,pending,disabled}},
//    vehicles{by_type[{type,total}], approved, pending, documents{expired,expiring}, warning_days},
//    revenue{total, by_month[{month,total}]}, delivery_speed{avg_minutes}, rto{weighed, rto, rate_pct},
//    deliveries_by_day[{date,total}]}}
require_once __DIR__ . '/_common.php';

requireMethod('GET');
$service = new StatsService();
$adminId = currentAdminId($service);

handle('stats', fn () => ['stats' => $service->dashboard($adminId)]);
