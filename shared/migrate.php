<?php
// Database setup: applies every db/migrations/*.sql file that hasn't run yet, in order,
// and remembers which ones ran in the schema_migrations table. Safe to run again and again.
declare(strict_types=1);

const MIGRATION_LOCK_ID = 31002026;   // any fixed number; used with pg_advisory_lock

/** Run the pending migrations. Returns the file names that were applied this time. */
function run_migrations(PDO $pdo, string $dir): array
{
    // Only one copy of the app may migrate at a time (Cloud Run can start several at once).
    $pdo->query('SELECT pg_advisory_lock(' . MIGRATION_LOCK_ID . ')');
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            filename   VARCHAR(255) PRIMARY KEY,
            applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )');

        $done = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $files = glob(rtrim($dir, '/') . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        $applied = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $done, true)) {
                continue;
            }
            $sql = preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($file));   // drop a Notepad BOM
            $pdo->beginTransaction();   // Postgres can roll back table changes, so a half-done migration never sticks
            try {
                foreach (split_sql($sql) as $statement) {
                    $pdo->exec($statement);
                }
                $pdo->prepare('INSERT INTO schema_migrations (filename) VALUES (?)')->execute([$name]);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw new RuntimeException("Migration {$name} failed: " . $e->getMessage(), 0, $e);
            }
            $applied[] = $name;
        }
        return $applied;
    } finally {
        $pdo->query('SELECT pg_advisory_unlock(' . MIGRATION_LOCK_ID . ')');
    }
}

/** Split a .sql file into single statements (drops -- comments; statements end with ; at a line end). */
function split_sql(string $sql): array
{
    $lines = array_filter(
        preg_split('/\R/', $sql),
        fn($line) => !preg_match('/^\s*--/', $line)
    );
    $statements = preg_split('/;\s*(\R|$)/', implode("\n", $lines));
    return array_values(array_filter(array_map('trim', $statements), fn($s) => $s !== ''));
}

/**
 * Solves the "who approves the very first admin?" problem.
 * If there's no approved admin yet and INITIAL_ADMIN_EMAIL / INITIAL_ADMIN_PASSWORD are set,
 * create that account as an approved, email-verified admin on the Business plan.
 */
function bootstrap_first_admin(PDO $pdo, ?string $email, ?string $password): string
{
    if (count_approved_admins($pdo) > 0) {
        return 'An approved admin already exists. Nothing to do.';
    }
    $email = normalize_email((string) $email);
    if ($email === '' || (string) $password === '') {
        return 'No admin yet. Set INITIAL_ADMIN_EMAIL and INITIAL_ADMIN_PASSWORD to create one.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !password_is_strong((string) $password)) {
        return 'INITIAL_ADMIN_EMAIL or INITIAL_ADMIN_PASSWORD is not valid (password needs 8+ characters with a letter and a number).';
    }

    $existing = find_user_by_email($pdo, $email);
    if ($existing) {
        $pdo->prepare("UPDATE users SET role = 'admin', admin_status = 'approved', email_verified = TRUE WHERE id = ?")
            ->execute([$existing['id']]);
        return "Promoted {$email} to approved admin.";
    }
    $pdo->prepare("INSERT INTO users (first_name, last_name, email, password_hash, role, admin_status, email_verified, plan)
                   VALUES ('Site', 'Admin', ?, ?, 'admin', 'approved', TRUE, 'business')")
        ->execute([$email, password_hash((string) $password, PASSWORD_DEFAULT)]);
    return "Created the first admin account: {$email}";
}
