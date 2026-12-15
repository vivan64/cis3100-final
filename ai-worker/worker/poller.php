<?php
// LOCAL mode only: there's no Pub/Sub on your laptop, so this loop takes the next PENDING asset
// from Postgres (FOR UPDATE SKIP LOCKED, so the table works like a job queue) and processes it.
// docker-compose runs this as the ai-worker container's command.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../../shared/bootstrap.php';

$pdo = null;
for ($try = 1; $try <= 30 && !$pdo; $try++) {
    try {
        $pdo = db();
        $pdo->query('SELECT 1 FROM assets LIMIT 1');   // also waits for the app to finish the migrations
    } catch (PDOException $e) {
        $pdo = null;
        fwrite(STDOUT, "[poller] Waiting for the database ({$try}/30)...\n");
        sleep(2);
    }
}
if (!$pdo) {
    fwrite(STDERR, "[poller] Could not reach the database.\n");
    exit(1);
}

fwrite(STDOUT, '[poller] Ready. Mode: ' . env_mode() . ', AI: ' . ai_mode() . ". Waiting for uploads...\n");
run_poller($pdo, blob_storage(), ai_client());
fwrite(STDOUT, "[poller] Stopped.\n");
