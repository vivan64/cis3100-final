<?php
// The AI worker's Pub/Sub push endpoint (CLOUD mode).
// Cloud Run is deployed with --no-allow-unauthenticated, so Google's IAM rejects any request that isn't
// signed by the pubsub-invoker service account. Random people on the internet can't call this.
declare(strict_types=1);
define('APP_NO_SESSION', true);
require __DIR__ . '/../../shared/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(200, ['service' => 'ai-worker', 'mode' => env_mode(), 'ai' => ai_mode()]);
}

try {
    [$status, $payload] = handle_pubsub_push(db(), (string) file_get_contents('php://input'), blob_storage(), ai_client(), cfg('GCS_BUCKET'));
} catch (Throwable $e) {
    // e.g. the database restarting. 500 = nack, so Pub/Sub redelivers the message later.
    error_log('[worker] ' . get_class($e) . ': ' . $e->getMessage());
    [$status, $payload] = [500, ['result' => 'error']];
}
json_response($status, $payload);
