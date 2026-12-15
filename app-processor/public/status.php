<?php
// The dashboard polls this every few seconds to show each asset's state (PENDING -> PROCESSING -> COMPLETED ...).
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();
$user = require_login_json($pdo);
session_write_close();   // read-only from here on, so polling never blocks other requests

$userId = (int) $user['id'];
$assets = list_assets($pdo, $userId, 50);
$counts = asset_status_counts($pdo, $userId);
$plan = plan_info($user['plan']);

json_response(200, [
    'assets' => array_map('asset_summary', $assets),
    'counts' => $counts,
    'active' => ($counts['PENDING'] + $counts['PROCESSING'] + $counts['RETRYING']) > 0,
    'usage'  => ['used' => monthly_usage($pdo, $userId), 'limit' => $plan['monthly_assets'], 'plan' => $plan['name']],
]);
