<?php

namespace App\Services;

use Illuminate\Database\ConnectionInterface;

/**
 * 版の mst DB・基底 DB のスキーマ検査（`mst_%` の表の一覧・構造・スキーマ版）。DB の作成・削除・行の入出力には触れない
 *
 * 設計: docs/design/master-distribution/db.md 4.4（スキーマ版）・4.8
 *
 * - 接続は呼び出し側が呼び出し時に渡す（`MasterVersionDatabase::connection()`）。`MasterVersionDatabase` が `inspector` として公開し、呼び出し側が直接使う
 * - 算出は api 側の `packages/nexus-core/src/MasterDeploy/MstSchemaFingerprint.php` と同じにする（変えるときは両方を直す。
 *   一致は `MstSchemaFingerprintParityTest` が確かめる）
 */
class MasterSchemaInspector
{
    /** `MasterRowStore::JSON_FLAGS`（行の書き出し）・`MasterArtifactBuilder::JSON_FLAGS` と同じ値の定義（それぞれ private。値を変えるときは揃える） */
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @return list<string> `mst_%` の表名（バイト順）
     */
    public function listTables(ConnectionInterface $connection, string $database): array
    {
        $rows = $connection->select(
            "SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE 'mst\\_%'",
            [$database],
        );
        $list = array_map(static fn ($row): string => (string) $row->table_name, $rows);
        sort($list, SORT_STRING);

        return $list;
    }

    /**
     * `mst_%` の全表の構造（列・索引）。スキーマ版と schema.json の元
     *
     * api 側の `mst:migrate-versions` も同じ算出で指紋を更新する（`packages/nexus-core/src/MasterDeploy/MstSchemaFingerprint.php`。
     * 変えるときは両方を直す。一致は `MstSchemaFingerprintParityTest` が確かめる）。
     *
     * 型は表示幅を落とす（`int(11)` → `int`）。既定値は文字列か null。コメント・AUTO_INCREMENT の現在値は含めない。
     *
     * @return list<array{name: string, columns: list<array{name: string, type: string, nullable: bool, default: ?string, key: string}>, indexes: list<array{name: string, unique: bool, columns: list<string>}>}>
     */
    public function schemaDefinition(ConnectionInterface $connection, string $database): array
    {
        $columnRows = $connection->select(
            "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, ORDINAL_POSITION AS ordinal, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default, COLUMN_KEY AS column_key FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE 'mst\\_%'",
            [$database],
        );
        $indexRows = $connection->select(
            "SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name, NON_UNIQUE AS non_unique, SEQ_IN_INDEX AS seq, COLUMN_NAME AS column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE 'mst\\_%'",
            [$database],
        );

        /** @var array<string, array<int, array<string, mixed>>> $columns */
        $columns = [];
        foreach ($columnRows as $row) {
            $columns[(string) $row->table_name][(int) $row->ordinal] = [
                'name' => (string) $row->column_name,
                'type' => preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', (string) $row->column_type),
                'nullable' => (string) $row->is_nullable === 'YES',
                'default' => $row->column_default === null ? null : (string) $row->column_default,
                'key' => (string) $row->column_key,
            ];
        }
        /** @var array<string, array<string, array{unique: bool, seq: array<int, string>}>> $indexes */
        $indexes = [];
        foreach ($indexRows as $row) {
            $index = &$indexes[(string) $row->table_name][(string) $row->index_name];
            $index['unique'] = (int) $row->non_unique === 0;
            $index['seq'][(int) $row->seq] = (string) $row->column_name;
            unset($index);
        }

        $tableNames = array_keys($columns);
        sort($tableNames, SORT_STRING);
        $result = [];
        foreach ($tableNames as $table) {
            ksort($columns[$table]);
            $indexList = [];
            $indexNames = array_keys($indexes[$table] ?? []);
            sort($indexNames, SORT_STRING);
            foreach ($indexNames as $name) {
                ksort($indexes[$table][$name]['seq']);
                $indexList[] = ['name' => $name, 'unique' => $indexes[$table][$name]['unique'], 'columns' => array_values($indexes[$table][$name]['seq'])];
            }
            $result[] = ['name' => $table, 'columns' => array_values($columns[$table]), 'indexes' => $indexList];
        }

        return $result;
    }

    /**
     * 行の並びに使う ORDER BY 句（`ORDER BY` の語は含まない）。主キーの昇順で、複合主キーは PRIMARY インデックスの列順（`SEQ_IN_INDEX` 順。表の列順ではない）。
     * 文字列列は BINARY（照合順序に依らない）、数値列は数値順。主キーが無い表は全列（表の列順）。
     * 行の書き出し（`MasterRowStore`）と配信 SQLite（`MasterDataExporter`）が同じ並びになるよう、並びはここだけで作る。
     *
     * @param  array{columns: list<array{name: string, type: string}>, indexes: list<array{name: string, columns: list<string>}>}  $tableDefinition  schemaDefinition() の 1 表分
     */
    public function primaryKeyOrderBy(array $tableDefinition): string
    {
        $types = [];
        foreach ($tableDefinition['columns'] as $column) {
            $types[$column['name']] = strtolower($column['type']);
        }
        $keyColumns = [];
        foreach ($tableDefinition['indexes'] as $index) {
            if ($index['name'] === 'PRIMARY') {
                $keyColumns = $index['columns'];
            }
        }
        if ($keyColumns === []) {
            $keyColumns = array_keys($types);
        }
        $parts = [];
        foreach ($keyColumns as $name) {
            $quoted = MasterDatabaseNaming::quote($name);
            $numeric = preg_match('/^(int|bigint|tinyint|smallint|mediumint|decimal|float|double|numeric)/', $types[$name] ?? '') === 1;
            $parts[] = $numeric ? "{$quoted} ASC" : "BINARY {$quoted} ASC";
        }

        return implode(', ', $parts);
    }

    /**
     * スキーマ版（schema_fingerprint）= `mst_%` の全表の列・索引の構造の SHA-256
     *
     * @param  list<array<string, mixed>>|null  $definition  schemaDefinition() の結果（省略時はここで読む）
     */
    public function schemaFingerprint(ConnectionInterface $connection, string $database, ?array $definition = null): string
    {
        return hash('sha256', json_encode($definition ?? $this->schemaDefinition($connection, $database), self::JSON_FLAGS));
    }
}
