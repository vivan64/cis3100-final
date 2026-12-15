<?php
// GET  asset.php?id=...  -> everything about one asset (for the details pop-up)
// POST asset.php         -> action=delete removes the asset and its stored file
// Every query includes the logged-in user's id, so nobody can read or delete someone else's assets.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();
$user = require_login_json($pdo);
$userId = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_json();
    $id = (string) ($_POST['id'] ?? '');
    if (($_POST['action'] ?? '') !== 'delete') {
        json_response(400, ['error' => 'Unknown action.']);
    }
    if (!delete_asset($pdo, blob_storage(), $id, $userId)) {
        json_response(404, ['error' => 'Asset not found.']);
    }
    json_response(200, ['message' => 'Deleted.']);
}

session_write_close();
$asset = find_asset($pdo, (string) ($_GET['id'] ?? ''), $userId);
if (!$asset) {
    json_response(404, ['error' => 'Asset not found.']);
}

$details = asset_summary($asset) + [
    'summary'     => $asset['summary'],
    'tags'        => $asset['tags'],
    'metadata'    => $asset['extracted_metadata'],
    'ai_model'    => $asset['ai_model'],
    'completed'   => short_time($asset['completed_at']),
    'file_url'    => $asset['storage_uri'] ? 'file.php?id=' . rawurlencode($asset['id']) : null,
    'can_similar' => $asset['status'] === 'COMPLETED' && ($asset['has_image_embedding'] || $asset['has_text_embedding']),
];
json_response(200, ['asset' => $details]);
