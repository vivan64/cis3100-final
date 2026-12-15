<?php
// POST a file here (jQuery from the dashboard). It never waits for the AI:
//   1. checks login, CSRF, size, real file type, rate limit and monthly plan quota
//   2. saves a PENDING row and the file (Docker volume locally, Cloud Storage in the cloud)
//   3. answers 202 Accepted right away
// In the cloud, the new Cloud Storage object fires an OBJECT_FINALIZE event -> Pub/Sub -> ai-worker.
// Locally, the ai-worker's poller notices the PENDING row. Either way: zero synchronous blocking.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(405, ['error' => 'Use POST.'], ['Allow' => 'POST']);
}
$user = require_login_json($pdo);
csrf_check_json();
$userId = (int) $user['id'];

// A file bigger than post_max_size makes PHP throw away the whole request, so $_FILES is empty.
$file = $_FILES['file'] ?? null;
if (!is_array($file) || is_array($file['error'])) {
    $tooBig = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > max_upload_bytes();
    json_response($tooBig ? 413 : 400, ['error' => $tooBig
        ? 'That file is too big. The limit is ' . (int) (max_upload_bytes() / 1048576) . ' MB.'
        : 'Choose a file to upload.']);
}
if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file['size'] > max_upload_bytes()) {
    json_response(413, ['error' => 'That file is too big. The limit is ' . (int) (max_upload_bytes() / 1048576) . ' MB.']);
}
if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
    json_response(400, ['error' => 'The upload didn\'t finish. Please try again.']);
}
if ((int) $file['size'] === 0) {
    json_response(400, ['error' => 'That file is empty.']);
}

$filename = safe_filename((string) $file['name']);

// Trust the file's actual bytes, not its name or what the browser claims.
$mime = normalize_mime((string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']));
$service = service_for_mime($mime);
if ($service === null) {
    $asset = record_rejected_upload($pdo, $userId, $filename, $mime, (int) $file['size'],
        "Unsupported file type ({$mime}). Upload a photo (JPG, PNG, WEBP), a PDF, an audio file or a short video.");
    json_response(415, ['error' => $asset['error'], 'asset' => asset_summary($asset)]);
}

// Rate limit: protects us (and our Vertex AI quota) from a runaway script.
$perMinute = max(1, (int) cfg('UPLOADS_PER_MINUTE', '10'));
if (recent_upload_count($pdo, $userId, 60) >= $perMinute) {
    json_response(429, ['error' => "Slow down: you can upload {$perMinute} files a minute. Try again shortly."], ['Retry-After' => '60']);
}

// Plan quota (the business model): Starter 25, Seller Pro 500, Business 5,000 per month.
$plan = plan_info($user['plan']);
if (monthly_usage($pdo, $userId) >= $plan['monthly_assets']) {
    json_response(402, ['error' => "You've used all {$plan['monthly_assets']} listings in your {$plan['name']} plan this month. Upgrade on the Plans page for more."]);
}

$marketplace = (string) ($_POST['marketplace'] ?? 'general');
if (!isset(marketplaces()[$marketplace])) {
    $marketplace = 'general';
}

// Make the id first, so the storage path (and the event the worker gets) already contains it.
$assetId = uuid_v4();
$key = storage_key_for($userId, $assetId, $filename);
$storage = blob_storage();
$uri = is_cloud() ? 'gs://' . cfg('GCS_BUCKET') . '/' . $key : 'local://' . $key;

$asset = create_asset($pdo, $assetId, $userId, $filename, $mime, (int) $file['size'], $service, $marketplace, $uri);
try {
    $storage->put($key, $file['tmp_name'], $mime, ['assetId' => $assetId, 'userId' => (string) $userId]);
} catch (Throwable $e) {
    error_log('[upload] storage failed: ' . $e->getMessage());
    fail_asset($pdo, $assetId, 'Could not save the file to storage. Please try again.');
    json_response(503, ['error' => 'Storage is temporarily unavailable. Please try again in a minute.']);
}
mark_asset_uploaded($pdo, $assetId);

json_response(202, ['message' => 'Uploaded. The AI is working on it.', 'asset' => asset_summary($asset)]);
