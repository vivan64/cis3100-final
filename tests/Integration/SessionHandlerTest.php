<?php
// Logins are stored in Postgres so any Cloud Run copy of the app can serve any click.
declare(strict_types=1);

final class SessionHandlerTest extends DatabaseTestCase
{
    public function testSessionDataSurvivesARoundTrip(): void
    {
        $handler = new DbSessionHandler($this->pdo, 3600);
        $data = 'user_id|i:7;flash|a:0:{}' . "\0binary-safe";
        $this->assertTrue($handler->write('abc123', $data));
        $this->assertSame($data, $handler->read('abc123'));
        $this->assertTrue($handler->validateId('abc123'));
    }

    public function testUnknownSessionIdsAreRefused(): void
    {
        $handler = new DbSessionHandler($this->pdo, 3600);
        $this->assertSame('', $handler->read('never-issued'));
        $this->assertFalse($handler->validateId('never-issued'), 'strict mode stops session fixation');
    }

    public function testDestroyAndExpiry(): void
    {
        $handler = new DbSessionHandler($this->pdo, 3600);
        $handler->write('gone', 'x');
        $handler->destroy('gone');
        $this->assertSame('', $handler->read('gone'));

        $handler->write('old', 'x');
        $this->pdo->exec("UPDATE sessions SET updated_at = NOW() - INTERVAL '2 hours' WHERE id = 'old'");
        $this->assertSame('', $handler->read('old'), 'expired sessions are not readable');
        $this->assertSame(1, $handler->gc(3600));
    }
}
