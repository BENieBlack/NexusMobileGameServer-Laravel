<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * 版ごとの mst DB（版の DB・作業用 DB）のライフサイクル（存在確認・名前の保護・基底 DB からの作成・削除）。命名・スキーマ検査・行の入出力は
 * 部品（`naming`・`inspector`・`rows`。MasterDatabaseNaming・MasterSchemaInspector・MasterRowStore）を公開し、呼び出し側が直接使う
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
    /** 命名・設定の検査（DB に触れない） */
    public readonly MasterDatabaseNaming $naming;

    /** スキーマ検査（接続は呼び出し側が渡す） */
    public readonly MasterSchemaInspector $inspector;

    /** 行の入出力（接続は呼び出し側が渡す） */
    public readonly MasterRowStore $rows;

    public function __construct(?MasterImportService $importService = null)
    {
        $this->naming = new MasterDatabaseNaming;
        $this->inspector = new MasterSchemaInspector;
        $this->rows = new MasterRowStore($this->inspector, $importService);
    }

    // ---- DB の存在・作成・削除（4.3・4.6） ----

    public function connection(): ConnectionInterface
    {
        return DB::connection('master');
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
        if (! $this->naming->isOwnName($database)) {
            $prefix = $this->naming->prefix();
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
        foreach ($this->inspector->listTables($connection, $this->naming->baseDatabase()) as $table) {
            $connection->statement('CREATE TABLE '.$quoted.'.'.MasterDatabaseNaming::quote($table).' LIKE '.MasterDatabaseNaming::quote($this->naming->baseDatabase()).'.'.MasterDatabaseNaming::quote($table));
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
        $base = $this->naming->baseDatabase();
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
}
