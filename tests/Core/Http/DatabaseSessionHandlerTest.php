<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\DatabaseSessionHandler;
use Core\Http\SessionStore;
use PHPUnit\Framework\TestCase;

final class DatabaseSessionHandlerTest extends TestCase
{
    public function testItReadsSessionDataWrittenByAnotherHandlerInstance(): void
    {
        $store = new InMemorySessionStore();
        $payload = 'site_user_id|s:36:"b90ae697-74ca-4e61-9f73-22995670225c";';
        $writer = new DatabaseSessionHandler($store, 3600);

        self::assertTrue($writer->open('', 'PHPSESSID'));
        self::assertTrue($writer->write('durable-session-id', $payload));
        self::assertTrue($writer->close());

        $reader = new DatabaseSessionHandler($store, 3600);
        self::assertTrue($reader->open('', 'PHPSESSID'));
        self::assertSame($payload, $reader->read('durable-session-id'));
        self::assertTrue($reader->close());
    }

    public function testItDoesNotReturnExpiredSessionData(): void
    {
        $store = new InMemorySessionStore();
        $handler = new DatabaseSessionHandler($store, 3600);

        self::assertTrue($handler->open('', 'PHPSESSID'));
        self::assertTrue($handler->write('expired-session-id', 'site_user_id|s:1:"x";'));
        self::assertTrue($handler->close());
        $store->expire('expired-session-id');

        self::assertTrue($handler->open('', 'PHPSESSID'));
        self::assertSame('', $handler->read('expired-session-id'));
        self::assertTrue($handler->close());
    }
}

final class InMemorySessionStore implements SessionStore
{
    /** @var array<string, array{payload: string, expiresAt: int}> */
    private array $sessions = [];

    public function lock(string $sessionId): bool
    {
        return true;
    }

    public function unlock(string $sessionId): bool
    {
        return true;
    }

    public function read(string $sessionId): ?string
    {
        $session = $this->sessions[$sessionId] ?? null;

        if ($session === null || $session['expiresAt'] <= time()) {
            return null;
        }

        return $session['payload'];
    }

    public function write(string $sessionId, string $payload, int $lifetimeSeconds): bool
    {
        $this->sessions[$sessionId] = [
            'payload' => $payload,
            'expiresAt' => time() + $lifetimeSeconds,
        ];

        return true;
    }

    public function destroy(string $sessionId): bool
    {
        unset($this->sessions[$sessionId]);

        return true;
    }

    public function gc(int $maxLifetime): int|false
    {
        $deleted = 0;

        foreach ($this->sessions as $sessionId => $session) {
            if ($session['expiresAt'] <= time()) {
                unset($this->sessions[$sessionId]);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function exists(string $sessionId): bool
    {
        return $this->read($sessionId) !== null;
    }

    public function expire(string $sessionId): void
    {
        if (isset($this->sessions[$sessionId])) {
            $this->sessions[$sessionId]['expiresAt'] = time() - 1;
        }
    }
}
