<?php

namespace Mrap\GraphCool\Tests\DataSource\Mysql;

use Mrap\GraphCool\DataSource\Mysql\MysqlConnector;
use Mrap\GraphCool\Tests\TestCase;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

class MysqlConnectorTest extends TestCase
{
    public function testExecute(): void
    {
        $mock = $this->createMock(PDOStatement::class);
        $mock->expects($this->once())
            ->method('execute')
            ->with(['b'])
            ->willReturn(true);
        $mock->expects($this->once())
            ->method('rowCount')
            ->willReturn(2);

        $mock2 = $this->createMock(PDO::class);
        $mock2->expects($this->once())
            ->method('prepare')
            ->with('a')
            ->willReturn($mock);

        $connector = new MysqlConnector();
        $connector->setPdo($mock2);

        $result = $connector->execute('a', ['b']);
        self::assertSame(2, $result);
    }

    public function testExecuteRaw(): void
    {
        $mock = $this->createMock(PDO::class);
        $mock->expects($this->once())
            ->method('exec')
            ->with('a')
            ->willReturn(3);

        $connector = new MysqlConnector();
        $connector->setPdo($mock);

        $result = $connector->executeRaw('a');
        self::assertSame(3, $result);
    }

    public function testFetch(): void
    {
        $mock = $this->createMock(PDOStatement::class);
        $expected = (object)['c'];
        $mock->expects($this->once())
            ->method('execute')
            ->with(['b']);
        $mock->expects($this->once())
            ->method('fetch')
            ->with(PDO::FETCH_OBJ)
            ->willReturn($expected);

        $mock2 = $this->createMock(PDO::class);
        $mock2->expects($this->once())
            ->method('prepare')
            ->with('a')
            ->willReturn($mock);

        $connector = new MysqlConnector();
        $connector->setPdo($mock2);

        $result = $connector->fetch('a', ['b']);
        self::assertSame($expected, $result);
    }

    public function testFetchNotFound(): void
    {
        $mock = $this->createMock(PDOStatement::class);
        $mock->expects($this->once())
            ->method('execute')
            ->with(['b']);
        $mock->expects($this->once())
            ->method('fetch')
            ->with(PDO::FETCH_OBJ)
            ->willReturn(false);

        $mock2 = $this->createMock(PDO::class);
        $mock2->expects($this->once())
            ->method('prepare')
            ->with('a')
            ->willReturn($mock);

        $connector = new MysqlConnector();
        $connector->setPdo($mock2);

        $result = $connector->fetch('a', ['b']);
        self::assertNull($result);
    }

    public function testFetchAll(): void
    {
        $mock = $this->createMock(PDOStatement::class);
        $mock->expects($this->once())
            ->method('execute')
            ->with(['b']);
        $mock->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_OBJ)
            ->willReturn([]);

        $mock2 = $this->createMock(PDO::class);
        $mock2->expects($this->once())
            ->method('prepare')
            ->with('a')
            ->willReturn($mock);

        $connector = new MysqlConnector();
        $connector->setPdo($mock2);

        $result = $connector->fetchAll('a', ['b']);
        self::assertSame([], $result);
    }

    public function testFetchColumn(): void
    {
        $mock = $this->createMock(PDOStatement::class);
        $mock->expects($this->once())
            ->method('execute')
            ->with(['b']);
        $mock->expects($this->once())
            ->method('fetchColumn')
            ->with(3)
            ->willReturn('c');

        $mock2 = $this->createMock(PDO::class);
        $mock2->expects($this->once())
            ->method('prepare')
            ->with('a')
            ->willReturn($mock);

        $connector = new MysqlConnector();
        $connector->setPdo($mock2);

        $result = $connector->fetchColumn('a', ['b'], 3);
        self::assertSame('c', $result);
    }

    private function incrementPdo(int $lastInsertId, bool $transaction, ?string &$sql): PDO
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects($this->once())
            ->method('fetchColumn')
            ->willReturn((string)$lastInsertId);

        $mock = $this->createMock(PDO::class);
        $mock->method('quote')->willReturnCallback(fn(string $value) => "'" . $value . "'");
        $mock->expects($transaction ? $this->once() : $this->never())
            ->method('beginTransaction');
        $mock->expects($this->once())
            ->method('exec')
            ->willReturnCallback(function (string $statementSql) use (&$sql) {
                $sql = $statementSql;
                return 1;
            });
        $mock->expects($this->once())
            ->method('query')
            ->with('SELECT LAST_INSERT_ID()')
            ->willReturn($statement);
        $mock->expects($transaction ? $this->once() : $this->never())
            ->method('commit');
        return $mock;
    }

    public function testIncrement(): void
    {
        $sql = null;
        $connector = new MysqlConnector();
        $connector->setPdo($this->incrementPdo(6, true, $sql));

        self::assertSame(6, $connector->increment('1', 'key', 0));
        self::assertSame(
            "INSERT INTO `increment` (`tenant_id`, `key`, `value`) VALUES ('1', 'key', LAST_INSERT_ID(1))"
            . ' ON DUPLICATE KEY UPDATE `value` = LAST_INSERT_ID(GREATEST(`value`, 0) + 1)',
            $sql
        );
    }

    public function testIncrementMin(): void
    {
        $sql = null;
        $connector = new MysqlConnector();
        $connector->setPdo($this->incrementPdo(8, true, $sql));

        self::assertSame(8, $connector->increment('1', 'key', 7));
        self::assertStringContainsString('LAST_INSERT_ID(8))', $sql);
        self::assertStringContainsString('LAST_INSERT_ID(GREATEST(`value`, 7) + 1)', $sql);
    }

    public function testIncrementDoesNotLockAMissingRowFirst(): void
    {
        // GraphCool#45: SELECT … FOR UPDATE on a missing row took a gap lock, and two new tenants
        // deadlocked on their INSERTs. The increment must be a single upsert.
        $sql = null;
        $connector = new MysqlConnector();
        $connector->setPdo($this->incrementPdo(1, true, $sql));

        $connector->increment('new-tenant', 'Customer.customer_number');
        self::assertStringNotContainsString('FOR UPDATE', $sql);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $sql);
    }

    public function testIncrementInsideCallersTransaction(): void
    {
        $sql = null;
        $connector = new MysqlConnector();
        $connector->setPdo($this->incrementPdo(3, false, $sql));

        self::assertSame(3, $connector->increment('1', 'history', 0, false));
    }

    public function testIncrementError(): void
    {
        $this->expectException(RuntimeException::class);

        $mock = $this->createMock(PDO::class);
        $mock->method('quote')->willReturnCallback(fn(string $value) => "'" . $value . "'");
        $mock->expects($this->once())
            ->method('beginTransaction');
        $mock->expects($this->once())
            ->method('exec')
            ->willThrowException(new PDOException('test'));
        $mock->expects($this->once())
            ->method('rollback');

        $connector = new MysqlConnector();
        $connector->setPdo($mock);

        $connector->increment('1', 'key');
    }

}