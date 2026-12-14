<?php

namespace Tests\Feature;

use App\Services\MasterSchemaInspector;
use App\Services\MasterVersionDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MasterSchemaInspector（`mst_%` の表の一覧・構造・スキーマ版。db.md 4.4）のテスト。実物の MySQL（db-core のテスト用 DB）に表を作って消す。
 * api 側との一致は MstSchemaFingerprintParityTest が確かめる
 */
class MasterSchemaInspectorTest extends TestCase
{
    private const TABLES = ['mst_insp_b', 'mst_insp_a'];

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            DB::connection('master')->statement("DROP TABLE IF EXISTS `{$table}`");
        }
        parent::tearDown();
    }

    private function createTables(): string
    {
        $connection = DB::connection('master');
        $connection->statement('CREATE TABLE `mst_insp_b` (`id` VARCHAR(64) NOT NULL, `flag` TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (`id`))');
        $connection->statement('CREATE TABLE `mst_insp_a` (`id` VARCHAR(64) NOT NULL, `name` VARCHAR(255) NULL, `price` INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (`id`), UNIQUE KEY `uq_name_price` (`name`, `price`), KEY `idx_price` (`price`))');

        return (string) $connection->getDatabaseName();
    }

    #[Test]
    public function list_tablesはmst_の表だけをバイト順で返す(): void
    {
        $database = $this->createTables();
        $connection = DB::connection('master');

        $list = (new MasterSchemaInspector)->listTables($connection, $database);

        $this->assertSame(array_values(array_intersect($list, self::TABLES)), ['mst_insp_a', 'mst_insp_b']);
        $this->assertSame($list, array_values(array_filter($list, fn (string $t): bool => str_starts_with($t, 'mst_'))));
        $sorted = $list;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $list);
    }

    #[Test]
    public function schema_definitionは列を順序どおり_型の表示幅を落とし_索引を名前順に返す(): void
    {
        $database = $this->createTables();

        $definition = (new MasterSchemaInspector)->schemaDefinition(DB::connection('master'), $database);
        $byName = array_column($definition, null, 'name');

        $this->assertSame(
            [
                ['name' => 'id', 'type' => 'varchar(64)', 'nullable' => false, 'default' => null, 'key' => 'PRI'],
                ['name' => 'name', 'type' => 'varchar(255)', 'nullable' => true, 'default' => null, 'key' => 'MUL'],
                ['name' => 'price', 'type' => 'int', 'nullable' => false, 'default' => '0', 'key' => 'MUL'],
            ],
            $byName['mst_insp_a']['columns'],
        );
        $this->assertSame(
            [
                ['name' => 'PRIMARY', 'unique' => true, 'columns' => ['id']],
                ['name' => 'idx_price', 'unique' => false, 'columns' => ['price']],
                ['name' => 'uq_name_price', 'unique' => true, 'columns' => ['name', 'price']],
            ],
            $byName['mst_insp_a']['indexes'],
        );
        $this->assertSame('tinyint', $byName['mst_insp_b']['columns'][1]['type']);
        $names = array_column($definition, 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
    }

    #[Test]
    public function schema_fingerprintは定義のsha256で_定義を渡しても省略しても同じ_ファサードとも一致する(): void
    {
        $database = $this->createTables();
        $connection = DB::connection('master');
        $inspector = new MasterSchemaInspector;
        $definition = $inspector->schemaDefinition($connection, $database);

        $expected = hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->assertSame($expected, $inspector->schemaFingerprint($connection, $database));
        $this->assertSame($expected, $inspector->schemaFingerprint($connection, $database, $definition));

        $facade = new MasterVersionDatabase;
        $this->assertSame($definition, $facade->schemaDefinition($database));
        $this->assertSame($expected, $facade->schemaFingerprint($database));
        $this->assertSame($inspector->listTables($connection, $database), $facade->listTables($database));
    }

    #[Test]
    public function 表や索引が変われば指紋も変わる(): void
    {
        $database = $this->createTables();
        $connection = DB::connection('master');
        $inspector = new MasterSchemaInspector;
        $before = $inspector->schemaFingerprint($connection, $database);

        $connection->statement('ALTER TABLE `mst_insp_b` ADD INDEX `idx_flag` (`flag`)');

        $this->assertNotSame($before, $inspector->schemaFingerprint($connection, $database));
    }
}
