<?php
// Health check: answers 200 only when the database is reachable.
define('APP_NO_SESSION', true);
require __DIR__ . '/../../shared/bootstrap.php';
try {
    db()->query('SELECT 1');
    json_response(200, ['status' => 'ok', 'service' => 'ai-worker', 'mode' => env_mode(), 'ai' => ai_mode()]);
} catch (Throwable $e) {
    json_response(503, ['status' => 'database unavailable']);
}
