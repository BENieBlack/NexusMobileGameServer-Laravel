<?php

namespace App\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

/**
 * 版ごとの mst DB の行の入出力（畳み後の採用行・成果物の NDJSON の投入、DB 間の行のコピー、NDJSON の書き出し、往復検査）。
 * DB の作成・削除・命名には触れない
 *
 * 設計: docs/design/master-distribution/db.md 6.5.1（行データ）・6.6（version_db）
 *
 * - 接続は呼び出し側が呼び出し時に渡す（`MasterVersionDatabase::connection()`）。トランザクションは渡された接続の上で張る。
 *   読み取り専用の接続（`readConnection`）だけは、ここで `master` 接続の設定から作る
 * - `MasterVersionDatabase` が `rows` として公開し、呼び出し側が直接使う。識別子の引用は `MasterDatabaseNaming::quote`、例外の文言は `MasterErrorMessage::safeMessage` を使う
 */
class MasterRowStore
{
    /** 行データの読み取り専用の接続名（`mst` と同じ設定に、値を MySQL の表記のまま文字列で返す PDO 属性を足したもの。db.md 6.5.1 の書き出しの正規化） */
    public const READ_CONNECTION = 'mst_artifact_read';

    /** 版の DB・配信 SQLite に入れる created_at・updated_at の固定値（build のたびに時刻が変わって hash が変わるのを避ける。db.md 6.5.1。仮置き） */
    public const FIXED_TIMESTAMP = '1970-01-01 00:00:00';

    /** 行データ（NDJSON）に含めず、投入時に固定値を入れる列 */
    public const AUTO_COLUMNS = ['created_at', 'updated_at'];

    private const INSERT_CHUNK = 500;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly MasterSchemaInspector $inspector,
        private readonly ?MasterImportService $importService = null,
    ) {}

    /** 行データの読み取り専用の接続（STRINGIFY_FETCHES・EMULATE_PREPARES。値は MySQL が返す表記のままの文字列になる） */
    public function readConnection(): ConnectionInterface
    {
        $config = (array) config('database.connections.master');
        $options = (array) ($config['options'] ?? []);
        $options[PDO::ATTR_STRINGIFY_FETCHES] = true;
        $options[PDO::ATTR_EMULATE_PREPARES] = true;
        $config['options'] = $options;
        if (config('database.connections.'.self::READ_CONNECTION) !== $config) {
            config(['database.connections.'.self::READ_CONNECTION => $config]);
            DB::purge(self::READ_CONNECTION);
        }

        return DB::connection(self::READ_CONNECTION);
    }

    /**
     * 畳み後の採用行を DB に入れる。DDL を終えた後に、全表を 1 つのトランザクションで入れる（500 行ずつ。db.md 6.6 の h）
     *
     * 行の変換は旧 import と同じ（NULL 可の列の空文字は NULL、rarity は型に合わせる）。シートの行に無い列は空文字から同じ規則で変換する。
     * created_at・updated_at は固定値。失敗したらロールバックして、表名と DB の文言（SQL・バインド値は含めない）を持つ RuntimeException を投げる。
     *
     * @param  array<string, array{adopted: array<int, array<string, mixed>>}>  $folded  MasterOverlayFolder::fold() の結果
     * @return array<string, int> 表名 => 入れた行数（行が 1 行以上の表だけ）
     *
     * @throws RuntimeException
     */
    public function loadFolded(ConnectionInterface $connection, string $database, array $folded): array
    {
        $definition = [];
        foreach ($this->inspector->schemaDefinition($connection, $database) as $table) {
            $definition[$table['name']] = $table;
        }
        $import = $this->importService ?? new MasterImportService;
        $loaded = [];

        $connection->beginTransaction();
        $current = '';
        try {
            foreach ($folded as $tableName => $fold) {
                if ($fold['adopted'] === []) {
                    continue;
                }
                $current = $tableName;
                if (! isset($definition[$tableName])) {
                    throw new RuntimeException('基底 DB に表がありません');
                }
                $loaded[$tableName] = $this->loadTable($connection, $import, $database, $definition[$tableName], $tableName, $fold['adopted']);
            }
            $connection->commit();
        } catch (Throwable $e) {
            try {
                $connection->rollBack();
            } catch (Throwable) {
                // ロールバックの失敗は元の例外を優先する（DB ごと DROP される）
            }

            throw new RuntimeException(($current !== '' ? "{$current}: " : '').MasterErrorMessage::safeMessage($e), 0, $e);
        }

        return $loaded;
    }

    /**
     * @param  array{name: string, columns: list<array{name: string, nullable: bool}>}  $tableDefinition
     * @param  array<int, array<string, mixed>>  $adopted
     */
    private function loadTable(ConnectionInterface $connection, MasterImportService $import, string $database, array $tableDefinition, string $tableName, array $adopted): int
    {
        $isL10n = str_ends_with($tableName, '__l10n');
        $idColumn = $isL10n ? substr($tableName, 0, -strlen('__l10n')).'_id' : 'id';

        $rows = [];
        $headerSet = [];
        foreach ($adopted as $entry) {
            $row = [$idColumn => $entry['id']];
            if ($isL10n) {
                $row['language'] = $entry['language'];
            }
            foreach ((array) $entry['columns'] as $column => $value) {
                $row[$column] = $value;
            }
            $row['deploy_key'] = $entry['deploy_key'];
            foreach (array_keys($row) as $column) {
                $headerSet[(string) $column] = true;
            }
            $rows[] = $row;
        }

        $nullable = [];
        $existing = [];
        foreach ($tableDefinition['columns'] as $column) {
            $existing[] = $column['name'];
            if ($column['nullable']) {
                $nullable[$column['name']] = true;
            }
        }
        $headers = array_values(array_filter(
            array_keys($headerSet),
            static fn (string $header): bool => in_array($header, $existing, true) && ! in_array($header, self::AUTO_COLUMNS, true),
        ));
        if ($headers === []) {
            throw new RuntimeException('シートの列が表の列に 1 つも対応しません');
        }
        $auto = array_values(array_intersect(self::AUTO_COLUMNS, $existing));
        $rarity = $import->rarityColumnsOf($tableName, $headers);

        $columnSql = implode(', ', array_map([MasterDatabaseNaming::class, 'quote'], [...$headers, ...$auto]));
        $rowPlaceholder = '('.implode(', ', array_fill(0, count($headers) + count($auto), '?')).')';
        $target = MasterDatabaseNaming::quote($database).'.'.MasterDatabaseNaming::quote($tableName);

        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $bindings = [];
            foreach ($chunk as $row) {
                foreach ($headers as $header) {
                    $bindings[] = $import->convertValue($header, $row[$header] ?? '', isset($nullable[$header]), $rarity[$header] ?? null);
                }
                foreach ($auto as $_) {
                    $bindings[] = self::FIXED_TIMESTAMP;
                }
            }
            $connection->insert(
                "INSERT INTO {$target} ({$columnSql}) VALUES ".implode(', ', array_fill(0, count($chunk), $rowPlaceholder)),
                $bindings,
            );
        }

        return count($rows);
    }

    /**
     * 成果物の行データ（`data/{表}.ndjson`）を DB に入れる（import・復元。db.md 6.6 の version_db）。DDL を終えた後に、全表を 1 つのトランザクションで
     * 500 行ずつ入れる。列は schema.json の `data_columns` のうち DB に実在するもの。値は文字列か null のまま束縛し、型は MySQL が決める
     * （6.5.1）。created_at・updated_at は固定値。失敗したらロールバックして、表名と DB の文言を持つ RuntimeException を投げる
     *
     * @param  string  $localDir  成果物のローカルのコピー（data/・schema.json がある）
     * @param  list<array{name: string, row_count: int, data_sha256: string}>  $manifestTables
     * @return array<string, int> 表名 => 入れた行数（行が 1 行以上の表だけ）
     *
     * @throws RuntimeException
     */
    public function loadNdjson(ConnectionInterface $connection, string $database, string $localDir, array $manifestTables): array
    {
        $localDir = rtrim($localDir, '/');
        $schema = json_decode((string) file_get_contents($localDir.'/schema.json'), true);
        $dataColumns = [];
        foreach ((array) ($schema['tables'] ?? []) as $table) {
            $dataColumns[(string) $table['name']] = (array) ($table['data_columns'] ?? []);
        }
        $existingTables = $this->inspector->listTables($connection, $database);
        $actualColumns = [];
        foreach ($this->inspector->schemaDefinition($connection, $database) as $table) {
            $actualColumns[$table['name']] = array_column($table['columns'], 'name');
        }
        $loaded = [];
        $current = '';
        $connection->beginTransaction();
        try {
            foreach ($manifestTables as $tableEntry) {
                $name = (string) $tableEntry['name'];
                if ((int) $tableEntry['row_count'] === 0) {
                    continue;
                }
                $current = $name;
                if (! in_array($name, $existingTables, true)) {
                    throw new RuntimeException('基底 DB に表がありません');
                }
                $columns = array_values(array_filter(
                    (array) ($dataColumns[$name] ?? []),
                    static fn ($column): bool => in_array($column, $actualColumns[$name], true),
                ));
                $auto = array_values(array_intersect(self::AUTO_COLUMNS, $actualColumns[$name]));
                $columnSql = implode(', ', array_map([MasterDatabaseNaming::class, 'quote'], [...$columns, ...$auto]));
                $placeholder = '('.implode(', ', array_fill(0, count($columns) + count($auto), '?')).')';
                $target = MasterDatabaseNaming::quote($database).'.'.MasterDatabaseNaming::quote($name);

                $handle = fopen($localDir.'/data/'.$name.'.ndjson', 'rb');
                if ($handle === false) {
                    throw new RuntimeException('行データを開けません');
                }
                $count = 0;
                try {
                    $chunk = [];
                    while (($line = fgets($handle)) !== false) {
                        $row = json_decode(rtrim($line, "\n"), true, 512, JSON_THROW_ON_ERROR);
                        $chunk[] = $row;
                        $count++;
                        if (count($chunk) >= self::INSERT_CHUNK) {
                            $this->insertNdjsonChunk($connection, $target, $columnSql, $placeholder, $columns, $auto, $chunk);
                            $chunk = [];
                        }
                    }
                    if ($chunk !== []) {
                        $this->insertNdjsonChunk($connection, $target, $columnSql, $placeholder, $columns, $auto, $chunk);
                    }
                } finally {
                    fclose($handle);
                }
                $loaded[$name] = $count;
            }
            $connection->commit();
        } catch (Throwable $e) {
            try {
                $connection->rollBack();
            } catch (Throwable) {
            }

            throw new RuntimeException(($current !== '' ? "{$current}: " : '').MasterErrorMessage::safeMessage($e), 0, $e);
        }

        return $loaded;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $auto
     * @param  list<array<string, string|null>>  $rows
     */
    private function insertNdjsonChunk(ConnectionInterface $connection, string $target, string $columnSql, string $placeholder, array $columns, array $auto, array $rows): void
    {
        $bindings = [];
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $value = $row[$column] ?? null;
                $bindings[] = $value === null ? null : (string) $value;
            }
            foreach ($auto as $_) {
                $bindings[] = self::FIXED_TIMESTAMP;
            }
        }
        $connection->insert("INSERT INTO {$target} ({$columnSql}) VALUES ".implode(', ', array_fill(0, count($rows), $placeholder)), $bindings);
    }

    /**
     * 別の DB の全表の行を、同じ名前の表へ写す（`INSERT ... SELECT`。作業用 DB → 版の DB）。表定義が同じ（LIKE で作った）前提。
     * 1 つのトランザクションで行う。失敗したらロールバックして例外
     *
     * @throws RuntimeException
     */
    public function copyRows(ConnectionInterface $connection, string $fromDatabase, string $toDatabase): void
    {
        $connection->beginTransaction();
        $current = '';
        try {
            foreach ($this->inspector->listTables($connection, $fromDatabase) as $table) {
                $current = $table;
                $connection->statement(
                    'INSERT INTO '.MasterDatabaseNaming::quote($toDatabase).'.'.MasterDatabaseNaming::quote($table).' SELECT * FROM '.MasterDatabaseNaming::quote($fromDatabase).'.'.MasterDatabaseNaming::quote($table)
                );
            }
            $connection->commit();
        } catch (Throwable $e) {
            try {
                $connection->rollBack();
            } catch (Throwable) {
            }

            throw new RuntimeException(($current !== '' ? "{$current}: " : '').MasterErrorMessage::safeMessage($e), 0, $e);
        }
    }

    // ---- 行データ（6.5.1 の NDJSON・往復検査） ----

    /**
     * 1 つの表の行を、主キー昇順（BINARY）・列は表の列順（created_at・updated_at を除く）の NDJSON にして、行数と SHA-256 を返す。
     * `$path` を渡すとファイルにも書く（親ディレクトリは呼び出し側が作る）。`$onRow` には各行（列名 => 文字列か null）を渡す
     *
     * 値はすべて JSON の文字列か null（型は schema.json が決める）。区切りは LF で、最後の行の後にも LF。空の表は 0 バイト。
     *
     * @param  array{name: string, columns: list<array{name: string, type: string, key: string}>, indexes: list<array{name: string, columns: list<string>}>}  $tableDefinition
     * @param  (callable(array<string, string|null>): void)|null  $onRow
     * @return array{row_count: int, sha256: string}
     *
     * @throws \JsonException 不正な UTF-8 など
     */
    public function exportRows(string $database, array $tableDefinition, ?string $path = null, ?callable $onRow = null): array
    {
        $columns = array_values(array_filter(
            array_column($tableDefinition['columns'], 'name'),
            static fn (string $name): bool => ! in_array($name, self::AUTO_COLUMNS, true),
        ));
        $select = implode(', ', array_map([MasterDatabaseNaming::class, 'quote'], $columns));
        $sql = "SELECT {$select} FROM ".MasterDatabaseNaming::quote($database).'.'.MasterDatabaseNaming::quote($tableDefinition['name']).' ORDER BY '.$this->orderBy($tableDefinition);

        $context = hash_init('sha256');
        $handle = $path === null ? null : fopen($path, 'wb');
        if ($path !== null && $handle === false) {
            throw new RuntimeException("行データを書けません: {$path}");
        }
        $count = 0;
        try {
            foreach ($this->readConnection()->cursor($sql) as $row) {
                $values = [];
                foreach ((array) $row as $name => $value) {
                    $values[(string) $name] = $value === null ? null : (string) $value;
                }
                $line = json_encode($values, self::JSON_FLAGS)."\n";
                hash_update($context, $line);
                if ($handle !== null) {
                    fwrite($handle, $line);
                }
                if ($onRow !== null) {
                    $onRow($values);
                }
                $count++;
            }
        } finally {
            if ($handle !== null) {
                fclose($handle);
            }
        }

        return ['row_count' => $count, 'sha256' => hash_final($context)];
    }

    /**
     * 往復検査: DB から行データを書き出した SHA-256 が、成果物の表ごとの `data_sha256` と一致するか（db.md 6.6）
     *
     * 比べる列は DB の現在の列から created_at・updated_at を除いたもの（マイグレーションで足した列があれば結果が変わる。
     * 成果物の schema.json の列だけに絞る処理は import の段階で足す。**仮置き**）。成果物に無い表・DB に無い表も不一致。
     *
     * @param  list<array{name: string, row_count: int, data_sha256: string}>  $manifestTables
     */
    public function roundTripMatches(ConnectionInterface $connection, string $database, array $manifestTables): bool
    {
        $definition = [];
        foreach ($this->inspector->schemaDefinition($connection, $database) as $table) {
            $definition[$table['name']] = $table;
        }
        if (count($definition) !== count($manifestTables)) {
            return false;
        }
        try {
            foreach ($manifestTables as $expected) {
                if (! isset($definition[$expected['name']])) {
                    return false;
                }
                $actual = $this->exportRows($database, $definition[$expected['name']]);
                if ($actual['sha256'] !== $expected['data_sha256'] || $actual['row_count'] !== (int) $expected['row_count']) {
                    return false;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * 主キー（複合は構成列の順）の昇順。文字列列は BINARY（照合順序に依らない）、数値列は数値順。主キーが無い表は全列
     *
     * @param  array{columns: list<array{name: string, type: string}>, indexes: list<array{name: string, columns: list<string>}>}  $tableDefinition
     */
    private function orderBy(array $tableDefinition): string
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
}
