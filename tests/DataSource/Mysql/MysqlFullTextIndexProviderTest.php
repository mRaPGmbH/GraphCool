<?php

namespace Mrap\GraphCool\Tests\DataSource\Mysql;

use Mrap\GraphCool\DataSource\Mysql\Mysql;
use Mrap\GraphCool\DataSource\Mysql\MysqlConnector;
use Mrap\GraphCool\DataSource\Mysql\MysqlFullTextIndexProvider;
use Mrap\GraphCool\Tests\TestCase;
use Mrap\GraphCool\Utils\StopWatch;
use PDO;
use PDOException;
use PDOStatement;

class MysqlFullTextIndexProviderTest extends TestCase
{
    public function testIndex(): void
    {
        $mockStatement = $this->createMock(PDOStatement::class);
        $mockStatement->expects($this->atLeastOnce())
            ->method('execute')
            ->withAnyParameters();

        $mockPdo = $this->createMock(PDO::class);
        $mockPdo->expects($this->atLeastOnce())
            ->method('exec');
        $mockPdo->expects($this->atLeastOnce())
            ->method('prepare')
            ->willReturn($mockStatement);

        $mockConnector = $this->createMock(MysqlConnector::class);
        $mockConnector->expects($this->atLeastOnce())
            ->method('pdo')
            ->willReturn($mockPdo);
        Mysql::setConnector($mockConnector);

        $provider = new MysqlFullTextIndexProvider();
        $provider->index('1', 'DummyModel', 'id-5');
        $provider->shutdown();
    }

    public function testDelete(): void
    {
        $mockPdo = $this->createMock(PDO::class);
        $mockPdo->expects($this->atLeastOnce())
            ->method('exec');

        $mockConnector = $this->createMock(MysqlConnector::class);
        $mockConnector->expects($this->atLeastOnce())
            ->method('pdo')
            ->willReturn($mockPdo);
        Mysql::setConnector($mockConnector);

        $provider = new MysqlFullTextIndexProvider();
        $provider->delete('1', 'DummyModel', 'id-5');
        $provider->shutdown();
    }

    public function testSearch(): void
    {
        $mockStatement = $this->createMock(PDOStatement::class);
        $mockStatement->expects($this->atLeastOnce())
            ->method('fetchAll')
            ->withAnyParameters()
            ->willReturn([(object)['node_id' => 'found-id']]);

        $mockPdo = $this->createMock(PDO::class);
        $mockPdo->expects($this->atLeastOnce())
            ->method('query')
            ->willReturn($mockStatement);

        $mockConnector = $this->createMock(MysqlConnector::class);
        $mockConnector->expects($this->atLeastOnce())
            ->method('pdo')
            ->willReturn($mockPdo);
        Mysql::setConnector($mockConnector);

        StopWatch::reset();
        $provider = new MysqlFullTextIndexProvider();
        $result = $provider->search('1', 'search words');

        self::assertSame(['found-id'], $result);
        self::assertSame(1, StopWatch::get()['SQL']['count'], 'search must show up in the slow_query timings');
    }

    public function testSearchFailure(): void
    {
        $mockPdo = $this->createMock(PDO::class);
        $mockPdo->expects($this->once())
            ->method('query')
            ->willThrowException(new PDOException('query failed'));

        $mockConnector = $this->createMock(MysqlConnector::class);
        $mockConnector->expects($this->atLeastOnce())
            ->method('pdo')
            ->willReturn($mockPdo);
        Mysql::setConnector($mockConnector);

        StopWatch::reset();
        $provider = new MysqlFullTextIndexProvider();
        $result = $provider->search('1', 'search words');

        self::assertSame([], $result);
        self::assertSame(1, StopWatch::get()['SQL']['count'], 'a failed search must be timed too');
    }

}