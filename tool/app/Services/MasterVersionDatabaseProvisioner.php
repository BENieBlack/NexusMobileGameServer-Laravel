<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 版の DB の採否・作成（db.md 6.6）。import 系（成果物の NDJSON から投入）と build（作業用 DB から INSERT SELECT）が共有する
 *
 * 状態を持たない。実行記録・created の更新は呼び出し側が `$beforeCreate` で行い、投入元の違いは `$load` で渡す
 * （`createFromBase` の後の `$load` を 1 つのトランザクションに包まない。DDL と DML は暗黙コミットを挟むため）。
 */
class MasterVersionDatabaseProvisioner
{
    public function __construct(private readonly MasterVersionDatabase $databases = new MasterVersionDatabase) {}

    /**
     * 既存の master の版の DB が「使える」か（6.6 の 2。① mst_dropped_at が NULL ② DB が実在 ③ スキーマ版が基底と一致 ④ 往復検査）。
     * `$manifestTables` が null のときは ④ を省く（成果物が無い巻き戻し。仮置き）
     *
     * @param  list<array{name: string, row_count: int, data_sha256: string}>|null  $manifestTables
     */
    public function isUsable(object $master, ?array $manifestTables, string $baseFingerprint): bool
    {
        $name = (string) $master->mst_database;

        return $master->mst_dropped_at === null
            && $this->databases->databaseExists($name)
            && $this->databases->inspector->schemaFingerprint($this->databases->connection(), $name) === $baseFingerprint
            && ($manifestTables === null || $this->databases->rows->roundTripMatches($this->databases->connection(), $name, $manifestTables));
    }

    /**
     * 版の DB を新しく用意する（既存の使える DB が無いとき。6.6 の 3）
     *
     * - 同じ名前の DB が既にある → sys の行が無い、または `$adoptableRowId` の行なら、中身（スキーマ版・往復検査）が成果物と一致するときだけ採用
     *   （この run が作ったものではないので `$beforeCreate` を呼ばない）。違えば mst_database_collision（触らない）。
     *   `$adoptableRowId` が null のときは「行が無い孤児」だけを採用する
     * - 無ければ作る（作る直前に `$beforeCreate` で実行記録へ名前を書く）。`$load` で行を投入し、往復検査をかける（合わなければ load_failed）
     *
     * @param  list<array{name: string, row_count: int, data_sha256: string}>  $tables
     * @param  Closure(string): mixed  $load  作った DB への行の投入（NDJSON・作業用 DB からのコピー）
     * @param  Closure(string): void  $beforeCreate  作る直前（mst_database の記録・recordCreated）
     * @param  bool  $forceCreate  true なら名前の衝突・採用の判定をせず、必ず新しく作る（dry run の一時の DB）
     * @return array{name: string, adopted: bool}
     *
     * @throws MasterDeployRunException
     */
    public function provision(string $name, string $schemaFingerprint, array $tables, ?int $adoptableRowId, Closure $load, Closure $beforeCreate, bool $forceCreate = false): array
    {
        if (! $forceCreate && $this->databases->databaseExists($name)) {
            $row = DB::connection('system')->table('sys_deploy_master')->where('mst_database', $name)->first();
            $adoptable = ($row === null || ($adoptableRowId !== null && (int) $row->id === $adoptableRowId))
                && $this->databases->inspector->schemaFingerprint($this->databases->connection(), $name) === $schemaFingerprint
                && $this->databases->rows->roundTripMatches($this->databases->connection(), $name, $tables);
            if (! $adoptable) {
                throw new MasterDeployRunException(
                    MasterDeployRunException::MST_DATABASE_COLLISION,
                    "同じ名前の版の DB が既にあり、再利用も採用もできません（hash が違う・使えない旧 DB・中身が合わない孤児）: {$name}。手動で確認してください。",
                    500,
                );
            }

            return ['name' => $name, 'adopted' => true];
        }

        // 作る直前に名前を実行記録へ書く（異常終了で残った DB を孤児として追えるように。db.md 4.7）
        $beforeCreate($name);
        try {
            $this->databases->createFromBase($name);
            $load($name);
        } catch (Throwable $e) {
            Log::error('マスターの DB への投入に失敗', ['exception' => $e]);
            throw new MasterDeployRunException(MasterDeployRunException::LOAD_FAILED, 'DB への投入に失敗しました: '.MasterErrorMessage::safeMessage($e), 500, previous: $e);
        }
        if (! $this->databases->rows->roundTripMatches($this->databases->connection(), $name, $tables)) {
            throw new MasterDeployRunException(MasterDeployRunException::LOAD_FAILED, "版の DB に入れた行が成果物と一致しません（往復検査の不一致）: {$name}", 500);
        }

        return ['name' => $name, 'adopted' => false];
    }
}
