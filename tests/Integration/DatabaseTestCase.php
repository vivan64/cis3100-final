<?php
// Base class for tests that need PostgreSQL + pgvector. Builds a clean test database from the migrations,
// then empties every table before each test.
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    /** A real 1x1 PNG, so getimagesize() accepts it. */
    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected static bool $schemaReady = false;
    protected PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        if (self::$schemaReady) {
            return;
        }
        $name = cfg('DB_NAME', 'listinglab_test');
        if (!str_contains($name, 'test')) {
            throw new RuntimeException("Refusing to run tests against '{$name}'. Use a database with 'test' in its name.");
        }
        $pdo = db();
        $pdo->exec('DROP TABLE IF EXISTS assets, sessions, users, schema_migrations CASCADE');
        run_migrations($pdo, APP_ROOT . '/db/migrations');
        self::$schemaReady = true;
    }

    protected function setUp(): void
    {
        $this->pdo = db();
        $this->pdo->exec('TRUNCATE assets, sessions, users RESTART IDENTITY CASCADE');
        $_SESSION = [];
    }

    /** Make a normal user and return its ID. */
    protected function makeUser(string $email = 'student@example.com', string $password = 'Passw0rd!', bool $adminApplicant = false): int
    {
        return create_user($this->pdo, [
            'first_name' => 'Test', 'last_name' => 'User', 'email' => $email, 'password' => $password,
        ], $adminApplicant);
    }

    protected function row(int $id): array
    {
        return find_user_by_id($this->pdo, $id);
    }

    protected function storage(): LocalBlobStorage
    {
        return new LocalBlobStorage(cfg('UPLOAD_DIR'));
    }

    /** Store a file and create its PENDING asset, the same way upload.php does. */
    protected function makeAsset(int $userId, string $filename, ?string $bytes = null, string $mime = 'image/png', string $marketplace = 'general'): array
    {
        $bytes ??= base64_decode(self::PNG);
        $id = uuid_v4();
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, $bytes);
        $uri = $this->storage()->put(storage_key_for($userId, $id, $filename), $tmp, $mime, ['assetId' => $id]);
        unlink($tmp);
        $asset = create_asset($this->pdo, $id, $userId, $filename, $mime, strlen($bytes), (string) service_for_mime($mime), $marketplace, $uri);
        mark_asset_uploaded($this->pdo, $id);
        return $asset;
    }

    protected function asset(string $id): array
    {
        return find_asset($this->pdo, $id);
    }

    protected function ai(): SimulatedAi
    {
        return new SimulatedAi(0);
    }

    /** Process whatever is waiting, like the ai-worker container does. */
    protected function runWorker(int $maxJobs = 10): int
    {
        return run_poller($this->pdo, $this->storage(), $this->ai(), $maxJobs);
    }

    /** Pretend the backoff time has passed. */
    protected function skipBackoff(string $id): void
    {
        $this->pdo->prepare('UPDATE assets SET next_attempt_at = NOW() WHERE id = ?')->execute([$id]);
    }
}
