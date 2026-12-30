<?php

declare(strict_types=1);

namespace Mrap\GraphCool\Tests\DataSource\Mysql;

use Mrap\GraphCool\DataSource\Mysql\Mysql;
use Mrap\GraphCool\DataSource\Mysql\MysqlDataProvider;
use Mrap\GraphCool\DataSource\Mysql\MysqlMigration;
use Mrap\GraphCool\Tests\TestCase;
use Mrap\GraphCool\Types\Enums\Result;
use Ramsey\Uuid\Uuid;

/**
 * Needs a throwaway MySQL: DB_CONNECTION, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD.
 */
class UpdateManyWhereTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('DB_HOST') === false) {
            self::markTestSkipped('DB_HOST is not set.');
        }
        require_once($this->dataPath() . '/app/Models/DummyModel.php');
        (new MysqlMigration())->migrate();
    }

    public function testUpdateManyOnlyChangesNodesMatchingWhere(): void
    {
        $tenant = Uuid::uuid4()->toString();
        $otherTenant = Uuid::uuid4()->toString();
        $nodes = [
            'match' => $this->insertNode($tenant, 'Huber'),
            'no match' => $this->insertNode($tenant, 'Maier'),
            'trashed' => $this->insertNode($tenant, 'Gruber', '2026-01-01 00:00:00'),
            'other tenant' => $this->insertNode($otherTenant, 'Huber'),
        ];

        $result = (new MysqlDataProvider())->updateMany($tenant, 'DummyModel', [
            'where' => ['column' => 'last_name', 'operator' => '=', 'value' => 'Huber'],
            'data' => ['last_name' => 'changed'],
        ]);

        self::assertSame([$nodes['match']], $result->ids);
        self::assertSame(
            [
                'match' => 'changed',
                'no match' => 'Maier',
                'trashed' => 'Gruber (trashed)',
                'other tenant' => 'Huber',
            ],
            array_map($this->state(...), $nodes)
        );
    }

    public function testUpdateManyIncludesTrashedNodesOnlyOnRequest(): void
    {
        $tenant = Uuid::uuid4()->toString();
        $live = $this->insertNode($tenant, 'Huber');
        $trashed = $this->insertNode($tenant, 'Huber', '2026-01-01 00:00:00');
        $provider = new MysqlDataProvider();

        $provider->updateMany($tenant, 'DummyModel', ['data' => ['last_name' => 'first']]);
        self::assertSame(['first', 'Huber (trashed)'], [$this->state($live), $this->state($trashed)]);

        $provider->updateMany($tenant, 'DummyModel', ['data' => ['last_name' => 'second'], 'result' => Result::WITH_TRASHED]);
        self::assertSame(['second', 'second'], [$this->state($live), $this->state($trashed)]);
    }

    private function insertNode(string $tenant, string $lastName, ?string $deletedAt = null): string
    {
        $id = Uuid::uuid4()->toString();
        Mysql::execute(
            'INSERT INTO `node` (`id`, `tenant_id`, `model`, `deleted_at`) VALUES (:id, :tenant, :model, :deleted_at)',
            [':id' => $id, ':tenant' => $tenant, ':model' => 'DummyModel', ':deleted_at' => $deletedAt]
        );
        Mysql::execute(
            'INSERT INTO `node_property` (`node_id`, `model`, `property`, `value_string`) VALUES (:id, :model, :property, :value)',
            [':id' => $id, ':model' => 'DummyModel', ':property' => 'last_name', ':value' => $lastName]
        );
        return $id;
    }

    private function state(string $id): string
    {
        $node = Mysql::fetch(
            'SELECT `value_string`, `node`.`deleted_at` FROM `node` JOIN `node_property` ON `node_id` = `id` WHERE `id` = :id',
            [':id' => $id]
        );
        return $node->value_string . ($node->deleted_at === null ? '' : ' (trashed)');
    }
}
