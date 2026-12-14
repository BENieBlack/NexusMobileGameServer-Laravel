<?php

namespace Nexus\Core\MasterDeploy;

use Illuminate\Support\Facades\DB;

/**
 * 版の mst DB のスキーマ版（`sys_deploy_master.schema_fingerprint`）の算出。api 側の `mst:migrate-versions` が使う
 *
 * 設計: docs/design/master-distribution/db.md 4.4・4.8
 *
 * 運営ツールの `tool/app/Services/MasterSchemaInspector.php` の `schemaDefinition()`・`schemaFingerprint()`（`MasterVersionDatabase` が委譲）と**同じ算出**にする
 * （`mst_%` の全表の列・索引の構造の SHA-256。型の表示幅を落とす正規化、並び順、JSON のフラグまで同じ）。
 * tool は packages を使わないので 2 か所に持ち、互いのコメントで参照する。変えるときは両方を直す
 * （一致は tool の `MstSchemaFingerprintParityTest` が、同じ DB に対する両者の結果を比べて確かめる）。
 */
class MstSchemaFingerprint
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function __construct(private readonly string $connection = 'master') {}

    /**
     * `mst_%` の全表の構造（列・索引）
     *
     * 型は表示幅を落とす（`int(11)` → `int`）。既定値は文字列か null。コメント・AUTO_INCREMENT の現在値は含めない。
     *
     * @return list<array{name: string, columns: list<array{name: string, type: string, nullable: bool, default: ?string, key: string}>, indexes: list<array{name: string, unique: bool, columns: list<string>}>}>
     */
    public function definition(string $database): array
    {
        $connection = DB::connection($this->connection);
        $columnRows = $connection->select(
            "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, ORDINAL_POSITION AS ordinal, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default, COLUMN_KEY AS column_key FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE 'mst\\_%'",
            [$database],
        );
        $indexRows = $connection->select(
            "SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name, NON_UNIQUE AS non_unique, SEQ_IN_INDEX AS seq, COLUMN_NAME AS column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE 'mst\\_%'",
            [$database],
        );

        /** @var array<string, array<int, array{name: string, type: string, nullable: bool, default: ?string, key: string}>> $columns */
        $columns = [];
        foreach ($columnRows as $row) {
            $columns[(string) $row->table_name][(int) $row->ordinal] = [
                'name' => (string) $row->column_name,
                'type' => (string) preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', (string) $row->column_type),
                'nullable' => (string) $row->is_nullable === 'YES',
                'default' => $row->column_default === null ? null : (string) $row->column_default,
                'key' => (string) $row->column_key,
            ];
        }
        /** @var array<string, array<string, bool>> $unique */
        $unique = [];
        /** @var array<string, array<string, array<int, string>>> $sequence */
        $sequence = [];
        foreach ($indexRows as $row) {
            $table = (string) $row->table_name;
            $name = (string) $row->index_name;
            $unique[$table][$name] = (int) $row->non_unique === 0;
            $sequence[$table][$name][(int) $row->seq] = (string) $row->column_name;
        }

        $tableNames = array_keys($columns);
        sort($tableNames, SORT_STRING);
        $result = [];
        foreach ($tableNames as $table) {
            ksort($columns[$table]);
            $indexList = [];
            $indexNames = array_keys($sequence[$table] ?? []);
            sort($indexNames, SORT_STRING);
            foreach ($indexNames as $name) {
                ksort($sequence[$table][$name]);
                $indexList[] = ['name' => $name, 'unique' => $unique[$table][$name], 'columns' => array_values($sequence[$table][$name])];
            }
            $result[] = ['name' => $table, 'columns' => array_values($columns[$table]), 'indexes' => $indexList];
        }

        return $result;
    }

    /**
     * スキーマ版 = `mst_%` の全表の列・索引の構造の SHA-256
     */
    public function fingerprint(string $database): string
    {
        return hash('sha256', json_encode($this->definition($database), self::JSON_FLAGS));
    }
}
