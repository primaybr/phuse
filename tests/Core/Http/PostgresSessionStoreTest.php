<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\PostgresSessionStore;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class PostgresSessionStoreTest extends TestCase
{
    public function testLockAcquiresImmediatelyWhenAvailable(): void
    {
        $pdo = $this->createMock(PDO::class);
        $lockStmt = $this->createMock(PDOStatement::class);
        $unlockStmt = $this->createMock(PDOStatement::class);

        $pdo->expects($this->exactly(2))
            ->method('prepare')
            ->willReturnMap([
                ['SELECT pg_try_advisory_lock(hashtext(:session_id))', $lockStmt],
                ['SELECT pg_advisory_unlock(hashtext(:session_id))', $unlockStmt],
            ]);

        $lockStmt->expects($this->once())
            ->method('execute')
            ->with([':session_id' => 'test-session-123']);

        $lockStmt->expects($this->once())
            ->method('fetchColumn')
            ->willReturn(true);

        $unlockStmt->expects($this->once())
            ->method('execute')
            ->with([':session_id' => 'test-session-123']);

        $store = new PostgresSessionStore($pdo);
        $this->assertTrue($store->lock('test-session-123'));
        $this->assertTrue($store->unlock('test-session-123'));
    }

    public function testLockFallsBackGracefullyOnTimeoutWithoutThrowing(): void
    {
        $pdo = $this->createMock(PDO::class);
        $stmt = $this->createMock(PDOStatement::class);

        $pdo->expects($this->once())
            ->method('prepare')
            ->with('SELECT pg_try_advisory_lock(hashtext(:session_id))')
            ->willReturn($stmt);

        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchColumn')->willReturn(false);

        $store = new PostgresSessionStore($pdo);

        $start = microtime(true);
        // Lock should return true gracefully after reaching bounded timeout (around 2s)
        $this->assertTrue($store->lock('contended-session-456'));
        $duration = microtime(true) - $start;

        $this->assertGreaterThanOrEqual(1.8, $duration);
        $this->assertLessThan(4.0, $duration);
    }

    public function testUnlockReleasesAdvisoryLock(): void
    {
        $pdo = $this->createMock(PDO::class);
        $lockStmt = $this->createMock(PDOStatement::class);
        $unlockStmt = $this->createMock(PDOStatement::class);

        $pdo->expects($this->exactly(2))
            ->method('prepare')
            ->willReturnMap([
                ['SELECT pg_try_advisory_lock(hashtext(:session_id))', $lockStmt],
                ['SELECT pg_advisory_unlock(hashtext(:session_id))', $unlockStmt],
            ]);

        $lockStmt->method('execute')->willReturn(true);
        $lockStmt->method('fetchColumn')->willReturn(true);

        $unlockStmt->expects($this->once())
            ->method('execute')
            ->with([':session_id' => 'session-to-unlock'])
            ->willReturn(true);

        $store = new PostgresSessionStore($pdo);
        $this->assertTrue($store->lock('session-to-unlock'));
        $this->assertTrue($store->unlock('session-to-unlock'));
    }

    public function testDestructAutomaticallyUnlocksHeldSession(): void
    {
        $pdo = $this->createMock(PDO::class);
        $lockStmt = $this->createMock(PDOStatement::class);
        $unlockStmt = $this->createMock(PDOStatement::class);

        $pdo->expects($this->exactly(2))
            ->method('prepare')
            ->willReturnMap([
                ['SELECT pg_try_advisory_lock(hashtext(:session_id))', $lockStmt],
                ['SELECT pg_advisory_unlock(hashtext(:session_id))', $unlockStmt],
            ]);

        $lockStmt->method('execute')->willReturn(true);
        $lockStmt->method('fetchColumn')->willReturn(true);

        $unlockStmt->expects($this->once())
            ->method('execute')
            ->with([':session_id' => 'session-held'])
            ->willReturn(true);

        $store = new PostgresSessionStore($pdo);
        $store->lock('session-held');
        unset($store); // Trigger __destruct
    }
}