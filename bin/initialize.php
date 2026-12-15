<?php
// Runs automatically every time the app-processor container starts (see docker/app-entrypoint.sh):
//   1. waits for the database,  2. applies new migrations,  3. creates the first admin if there isn't one.
// It lives outside the public folder, so nobody can open it in a browser.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../shared/bootstrap.php';

$pdo = null;
for ($try = 1; $try <= 30; $try++) {
    try {
        $pdo = db();
        break;
    } catch (PDOException $e) {
        fwrite(STDOUT, "[initialize] Waiting for the database ({$try}/30)...\n");
        sleep(2);
    }
}
if (!$pdo) {
    fwrite(STDERR, "[initialize] Could not reach the database. Check the DB_* settings.\n");
    exit(1);
}

$applied = run_migrations($pdo, APP_ROOT . '/db/migrations');
fwrite(STDOUT, '[initialize] Migrations applied: ' . ($applied ? implode(', ', $applied) : 'none (already up to date)') . "\n");
fwrite(STDOUT, '[initialize] ' . bootstrap_first_admin($pdo, cfg('INITIAL_ADMIN_EMAIL') ?: null, cfg('INITIAL_ADMIN_PASSWORD') ?: null) . "\n");
