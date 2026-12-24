<?php

declare(strict_types=1);

namespace Tests\Core;

use PHPUnit\Framework\TestCase;
use Core\Database\ConnectionPool;

final class ConnectionPoolTest extends TestCase
{
    public function testConnectionPoolInitializesWithDefaultCapacity(): void
    {
        $pool = new ConnectionPool([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'test',
            'username' => 'test',
            'password' => 'test',
        ], minConnections: 0, maxConnections: 50);

        $stats = $pool->getStats();
        $this->assertSame(0, $stats['total_connections']);
        $this->assertSame(50, $stats['max_connections']);
        $this->assertSame(0, $stats['busy_connections']);
    }

    public function testConnectionPoolHonorsEnvMaxOverride(): void
    {
        putenv('DB_POOL_MAX_CONNECTIONS=75');

        $pool = new ConnectionPool([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'test',
            'username' => 'test',
            'password' => 'test',
        ], minConnections: 0, maxConnections: 20);

        $stats = $pool->getStats();
        $this->assertSame(75, $stats['max_connections']);

        putenv('DB_POOL_MAX_CONNECTIONS');
    }
}
