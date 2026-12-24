<?php

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\Connection;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    public function testShortAliasesDelegateToTheUnderlyingHandles(): void
    {
        $rows = [['id' => 1], ['id' => 2]];

        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->expects($this->exactly(2))->method('fetchAll')->willReturn($rows);

        $pdo = $this->createMock(\PDO::class);
        $pdo->expects($this->once())->method('commit')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willReturn(true);

        $connection = (new \ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($connection, 'handler'))->setValue($connection, $pdo);
        (new \ReflectionProperty($connection, 'statement'))->setValue($connection, $statement);

        $this->assertSame($pdo, $connection->getPdo());
        $this->assertSame($rows, $connection->all());
        $this->assertSame($rows, $connection->resultSet());
        $connection->commit();
        $connection->rollBack();
    }
}
