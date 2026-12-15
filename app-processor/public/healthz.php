<?php
// Health check for Docker: answers 200 only when the database is reachable.
define('APP_NO_SESSION', true);   // health checks run every few seconds, so don't create sessions
require __DIR__ . '/../../shared/bootstrap.php';
try {
    db()->query('SELECT 1');
    json_response(200, ['status' => 'ok', 'service' => 'app-processor', 'mode' => env_mode()]);
} catch (Throwable $e) {
    json_response(503, ['status' => 'database unavailable']);
}
