<?php
// Seller Pro / Business feature: download every finished listing as a CSV for bulk upload to a marketplace.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();
$user = require_login($pdo);

if (!plan_info($user['plan'])['csv_export']) {
    flash('info', 'CSV export is part of the Seller Pro and Business plans.');
    redirect('plans.php');
}

$stmt = $pdo->prepare(
    "SELECT filename, title, category, array_to_string(tags, ', ') AS tags, price_low, price_high, summary,
            extracted_metadata->>'description' AS description, extracted_metadata->>'condition' AS condition,
            marketplace, completed_at
     FROM assets WHERE user_id = ? AND status = 'COMPLETED' ORDER BY completed_at DESC"
);
$stmt->execute([(int) $user['id']]);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="listinglab-export-' . date('Y-m-d') . '.csv"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // so Excel opens the UTF-8 correctly
fputcsv($out, ['File', 'Title', 'Category', 'Tags', 'Price low', 'Price high', 'Summary', 'Description', 'Condition', 'Marketplace', 'Completed (UTC)'], ',', '"', '\\');
while ($row = $stmt->fetch()) {
    fputcsv($out, array_map('csv_safe', array_map(fn($v) => $v === null ? '' : (string) $v, array_values($row))), ',', '"', '\\');
}
fclose($out);
