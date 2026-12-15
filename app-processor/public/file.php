<?php
// Streams one of YOUR uploaded files back to the browser (for the preview in the details pop-up).
// The bucket is private; files only come out through here, after a login + ownership check.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();
$user = require_login($pdo);
session_write_close();

$asset = find_asset($pdo, (string) ($_GET['id'] ?? ''), (int) $user['id']);
if (!$asset || !$asset['storage_uri'] || service_for_mime($asset['mime_type']) === null) {
    http_response_code(404);
    exit('Not found');
}

try {
    $bytes = blob_storage()->get($asset['storage_uri']);
} catch (Throwable $e) {
    http_response_code(404);
    exit('Not found');
}

header('Content-Type: ' . $asset['mime_type']);
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: inline; filename="' . str_replace('"', '', $asset['filename']) . '"');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
if ($asset['mime_type'] !== 'application/pdf') {   // (a sandbox CSP would break the browser's PDF viewer)
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox");
}
echo $bytes;
