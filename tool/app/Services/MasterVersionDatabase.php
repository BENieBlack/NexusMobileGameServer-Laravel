<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 版ごとの mst DB（版の DB・作業用 DB）の命名・作成・削除・スキーマ版・投入・行データの書き出し。命名・スキーマ検査・行の入出力の実体は
 * MasterDatabaseNaming・MasterSchemaInspector・MasterRowStore で、ここは同名のメソッドで委譲するファサード
 *
 * 設計: docs/design/master-distribution/db.md 4.1〜4.7（命名・作り方・スキーマ版・権限・孤児）、6.5.1（行データ）、6.6（version_db）
 *
 * - DB 名: 版の DB は `{APP_NAME}-{env}-master-{deploy_key}-{hash の先頭 16 文字}`、作業用 DB は
 *   `{APP_NAME}-{env}-master-work-{UTC の YYYYMMDDHHMMSS}-{ランダム 4 文字}`。基底 DB は `{APP_NAME}-{env}-master`
 * - 作り方: 基底 DB の `mst_%` の表定義を `CREATE TABLE ... LIKE` で複製する（マイグレーションは流さない。tool は packages を持たない）
 * - `DROP` の保護: 自環境の接頭辞 `{APP_NAME}-{env}-master-` が付き、基底 DB と一致しない名前だけ（`drop_forbidden`）
 * - tool の `mst` 接続は基底 DB を指す。別の DB は `db`.`table` と修飾して同じ接続から読み書きする（同じ MySQL サーバーであること。4.3）
 */
class MasterVersionDatabase
{
    private ?MasterDatabaseNaming $naming = null;

    private ?MasterSchemaInspector $inspector = null;

    private ?MasterRowStore $rowStore = null;

    public function __construct(private readonly ?MasterImportService $importService = null) {}

    // ---- 命名（4.1・4.2）。実体は MasterDatabaseNaming ----

    public function appName(): string
    {
        return $this->naming()->appName();
    }

    public function env(): string
    {
        return $this->naming()->env();
    }

    /** 基底 DB の期待する名前 `{APP_NAME}-{env}-master` */
    public function expectedBaseDatabase(): string
    {
        return $this->naming()->expectedBaseDatabase();
    }

    /** tool の `mst` 接続が指す DB（基底 DB） */
    public function baseDatabase(): string
    {
        return $this->naming()->baseDatabase();
    }

    /** 自環境の版の DB・作業用 DB の接頭辞（末尾のハイフンを含む） */
    public function prefix(): string
    {
        return $this->naming()->prefix();
    }

    public function versionName(int $deployKey, string $hash): string
    {
        return $this->naming()->versionName($deployKey, $hash);
    }

    public function workName(?CarbonInterface $now = null): string
    {
        return $this->naming()->workName($now);
    }

    /**
     * build・import の最初（排他の前）の設定の検査
     *
     * @throws MasterDeployRunException mst_database_name_too_long・base_database_mismatch
     */
    public function assertConfiguration(): void
    {
        $this->naming()->assertConfiguration();
    }

    private function naming(): MasterDatabaseNaming
    {
        return $this->naming ??= new MasterDatabaseNaming;
    }

    private function inspector(): MasterSchemaInspector
    {
        return $this->inspector ??= new MasterSchemaInspector;
    }

    private function rowStore(): MasterRowStore
    {
        return $this->rowStore ??= new MasterRowStore($this->inspector(), $this->importService);
    }

    // ---- DB の存在・作成・削除（4.3・4.6） ----

    public function connection(): ConnectionInterface
    {
        return DB::connection('master');
    }

    /** 行データの読み取り専用の接続（STRINGIFY_FETCHES・EMULATE_PREPARES。値は MySQL が返す表記のままの文字列になる）。実体は MasterRowStore */
    public function readConnection(): ConnectionInterface
    {
        return $this->rowStore()->readConnection();
    }

    public function databaseExists(string $database): bool
    {
        return $this->connection()->selectOne('SELECT 1 AS found FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$database]) !== null;
    }

    /**
     * 自環境の版の DB・作業用 DB の名前か（DROP・CREATE の保護。db.md 4.6）
     *
     * @throws MasterDeployRunException drop_forbidden
     */
    public function assertOwnName(string $database): void
    {
        if (! $this->naming()->isOwnName($database)) {
            $prefix = $this->prefix();
            throw new MasterDeployRunException(
                MasterDeployRunException::DROP_FORBIDDEN,
                "この名前の DB は作成・削除できません（自環境の接頭辞 {$prefix} が付いた版の DB・作業用 DB だけ）: {$database}",
                403,
            );
        }
    }

    /**
     * 基底 DB の `mst_%` の表定義を複製して新しい DB を作る（行は入れない。`migrations` 表だけは定義と行を写す）。名前が既にあれば失敗する
     *
     * @throws MasterDeployRunException drop_forbidden（名前の保護）
     */
    public function createFromBase(string $database): void
    {
        $this->assertOwnName($database);
        $connection = $this->connection();
        $quoted = MasterDatabaseNaming::quote($database);
        $connection->statement("CREATE DATABASE {$quoted} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        foreach ($this->listTables($this->baseDatabase()) as $table) {
            $connection->statement('CREATE TABLE '.$quoted.'.'.MasterDatabaseNaming::quote($table).' LIKE '.MasterDatabaseNaming::quote($this->baseDatabase()).'.'.MasterDatabaseNaming::quote($table));
        }
        $this->copyMigrationsTable($database);
    }

    /**
     * 基底 DB の `migrations` 表（定義と行）を複製する。基底 DB に無ければ何もしない
     *
     * api 側の `mst:migrate-versions` が、版の DB ごとの適用済みマイグレーションを `migrations` 表で知るための複製
     * （db.md 4.8。仮置き）。`mst_%` ではないので、指紋・listTables・copyRows には影響しない。
     * 既存の版（この複製が入る前に作った版）には `migrations` 表が無く、api 側が条件つきで初期化する。
     */
    private function copyMigrationsTable(string $database): void
    {
        $base = $this->baseDatabase();
        $found = $this->connection()->selectOne("SELECT 1 AS found FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'migrations' AND TABLE_TYPE = 'BASE TABLE'", [$base]);
        if ($found === null) {
            return;
        }
        $quoted = MasterDatabaseNaming::quote($database);
        $this->connection()->statement('CREATE TABLE '.$quoted.'.`migrations` LIKE '.MasterDatabaseNaming::quote($base).'.`migrations`');
        $this->connection()->statement('INSERT INTO '.$quoted.'.`migrations` SELECT * FROM '.MasterDatabaseNaming::quote($base).'.`migrations`');
    }

    /**
     * `DROP DATABASE IF EXISTS`。名前の保護を通ったものだけ
     *
     * @throws MasterDeployRunException drop_forbidden
     */
    public function drop(string $database): void
    {
        $this->assertOwnName($database);
        $this->connection()->statement('DROP DATABASE IF EXISTS '.MasterDatabaseNaming::quote($database));
    }

    /**
     * @return list<string> `mst_%` の表名（バイト順）。実体は MasterSchemaInspector
     */
    public function listTables(string $database): array
    {
        return $this->inspector()->listTables($this->connection(), $database);
    }

    // ---- スキーマ版（4.4）。実体は MasterSchemaInspector ----

    /**
     * `mst_%` の全表の構造（列・索引）。スキーマ版と schema.json の元
     *
     * @return list<array{name: string, columns: list<array{name: string, type: string, nullable: bool, default: ?string, key: string}>, indexes: list<array{name: string, unique: bool, columns: list<string>}>}>
     */
    public function schemaDefinition(string $database): array
    {
        return $this->inspector()->schemaDefinition($this->connection(), $database);
    }

    /**
     * スキーマ版（schema_fingerprint）= `mst_%` の全表の列・索引の構造の SHA-256
     *
     * @param  list<array<string, mixed>>|null  $definition  schemaDefinition() の結果（省略時はここで読む）
     */
    public function schemaFingerprint(string $database, ?array $definition = null): string
    {
        return $this->inspector()->schemaFingerprint($this->connection(), $database, $definition);
    }

    // ---- 投入（6.6 の work_db・version_db）・行データ（6.5.1 の NDJSON・往復検査）。実体は MasterRowStore ----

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
    public function loadFolded(string $database, array $folded): array
    {
        return $this->rowStore()->loadFolded($this->connection(), $database, $folded);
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
    public function loadNdjson(string $database, string $localDir, array $manifestTables): array
    {
        return $this->rowStore()->loadNdjson($this->connection(), $database, $localDir, $manifestTables);
    }

    /**
     * 別の DB の全表の行を、同じ名前の表へ写す（`INSERT ... SELECT`。作業用 DB → 版の DB）。表定義が同じ（LIKE で作った）前提。
     * 1 つのトランザクションで行う。失敗したらロールバックして例外
     *
     * @throws RuntimeException
     */
    public function copyRows(string $fromDatabase, string $toDatabase): void
    {
        $this->rowStore()->copyRows($this->connection(), $fromDatabase, $toDatabase);
    }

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
        return $this->rowStore()->exportRows($database, $tableDefinition, $path, $onRow);
    }

    /**
     * 往復検査: DB から行データを書き出した SHA-256 が、成果物の表ごとの `data_sha256` と一致するか（db.md 6.6）
     *
     * 比べる列は DB の現在の列から created_at・updated_at を除いたもの（マイグレーションで足した列があれば結果が変わる。
     * 成果物の schema.json の列だけに絞る処理は import の段階で足す。**仮置き**）。成果物に無い表・DB に無い表も不一致。
     *
     * @param  list<array{name: string, row_count: int, data_sha256: string}>  $manifestTables
     */
    public function roundTripMatches(string $database, array $manifestTables): bool
    {
        return $this->rowStore()->roundTripMatches($this->connection(), $database, $manifestTables);
    }
}
