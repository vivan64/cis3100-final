<?php
// Sessions are stored in PostgreSQL instead of the container's disk.
// Cloud Run can run several copies of the app and send each click to a different one,
// so the containers have to be stateless: the login has to live in the shared database.
declare(strict_types=1);

final class DbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public function __construct(private PDO $pdo, private int $lifetimeSeconds)
    {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $stmt = $this->pdo->prepare(
            'SELECT data FROM sessions WHERE id = ? AND updated_at > NOW() - make_interval(secs => ?)'
        );
        $stmt->execute([$id, $this->lifetimeSeconds]);
        $data = $stmt->fetchColumn();
        return $data === false ? '' : (string) base64_decode((string) $data);
    }

    public function write(string $id, string $data): bool
    {
        $this->pdo->prepare(
            'INSERT INTO sessions (id, data, updated_at) VALUES (?, ?, NOW())
             ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, updated_at = NOW()'
        )->execute([$id, base64_encode($data)]);
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
        return true;
    }

    public function gc(int $maxLifetime): int|false
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE updated_at < NOW() - make_interval(secs => ?)');
        $stmt->execute([$maxLifetime]);
        return $stmt->rowCount();
    }

    /** With session.use_strict_mode, PHP refuses session IDs we never issued (stops session fixation). */
    public function validateId(string $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM sessions WHERE id = ? AND updated_at > NOW() - make_interval(secs => ?)');
        $stmt->execute([$id, $this->lifetimeSeconds]);
        return $stmt->fetchColumn() !== false;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $this->pdo->prepare('UPDATE sessions SET updated_at = NOW() WHERE id = ?')->execute([$id]);
        return true;
    }
}

function start_app_session(): void
{
    $lifetime = 8 * 60 * 60;   // 8 hours
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.lazy_write', '1');
    ini_set('session.gc_maxlifetime', (string) $lifetime);
    session_set_save_handler(new DbSessionHandler(db(), $lifetime), true);

    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_name('listinglab_sid');
    session_set_cookie_params([
        'path'     => '/',
        'httponly' => true,    // JavaScript can't read the session cookie
        'samesite' => 'Lax',   // the cookie isn't sent on cross-site form posts
        'secure'   => $https,  // HTTPS only on Cloud Run
    ]);
    session_start();
}
