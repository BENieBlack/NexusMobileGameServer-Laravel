<?php

namespace App\Services;

use App\Exceptions\MasterDeployKeyException;
use App\Exceptions\MasterDeployRunException;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 段階 4 の操作（import・finalize・rollback・cancel-schedule・cleanup・deactivate/activate）の共通部分
 *
 * 設計: docs/design/master-distribution/db.md 3.6・4.2〜4.7・5 節・6.6、api.md 11 節・13 節
 *
 * - 排他: MasterDeployLock（system 接続の GET_LOCK。待たない）。取れなければ deploy_locked（実行記録は作らない）
 * - 実行記録: `tol_master_deploy_run`（tool 接続。各更新は autocommit。sys の COMMIT の前は書けなければ中止、後は握る）
 * - 失敗したときは、この run が新規に作った DB（`created`）だけを `DROP` する（4.7。ベストエフォート）。sys の COMMIT の成否が不明のときは DROP しない
 * - 版の DB の確定（`version_db`）: 既存の使える DB の再利用・孤児の採用・成果物の行データからの新規作成（6.6）
 * - schedule キーの破棄の失敗は成功のまま警告にする（3.6）
 *
 * MasterBuildRunner もこの基底を継承し、runLocked・failRun を共有する（start_at の検査・実行記録の更新・COMMIT 不明の確認・schedule キーの破棄なども同じ）。
 * 失敗時の DROP は、版の DB は keepDatabases（COMMIT の成否が不明）なら残し、作業用 DB（recordCreated の `$work`）は常に捨てる。
 */
abstract class MasterDeployOperation
{
    protected readonly MasterDeployLock $lock;

    protected readonly MasterVersionDatabase $databases;

    protected readonly MasterCacheInvalidator $invalidator;

    protected readonly MasterArtifactStore $store;

    protected readonly MasterDeployService $deployService;

    protected readonly MasterDeploySelector $selector;

    protected readonly MasterArtifactVerifier $verifier;

    protected readonly MasterRunRecord $runRecord;

    protected readonly MasterStartAtResolver $startAtResolver;

    protected readonly MasterVersionDatabaseProvisioner $provisioner;

    protected readonly MasterSysRegistrar $sysRegistrar;

    protected readonly MasterVersionRestorer $restorer;

    /** この呼び出しの実行状態（runLocked が create の後に差し替える。ロックなしの経路は resetState の空の run） */
    protected MasterDeployRun $run;

    public function __construct(
        ?MasterDeployLock $lock = null,
        ?MasterVersionDatabase $databases = null,
        ?MasterCacheInvalidator $invalidator = null,
        ?MasterArtifactStore $store = null,
        ?MasterDeployService $deployService = null,
        ?MasterDeploySelector $selector = null,
        ?MasterArtifactVerifier $verifier = null,
        ?MasterRunRecord $runRecord = null,
        ?MasterStartAtResolver $startAtResolver = null,
        ?MasterSysRegistrar $sys = null,
        ?MasterVersionRestorer $restorer = null,
    ) {
        $this->lock = $lock ?? new MasterDeployLock;
        $this->databases = $databases ?? new MasterVersionDatabase;
        $this->invalidator = $invalidator ?? new MasterCacheInvalidator;
        $this->store = $store ?? new MasterArtifactStore;
        $this->deployService = $deployService ?? new MasterDeployService;
        $this->selector = $selector ?? new MasterDeploySelector;
        $this->verifier = $verifier ?? new MasterArtifactVerifier;
        $this->runRecord = $runRecord ?? new MasterRunRecord;
        $this->startAtResolver = $startAtResolver ?? new MasterStartAtResolver;
        $this->provisioner = new MasterVersionDatabaseProvisioner($this->databases);
        $this->sysRegistrar = $sys ?? new MasterSysRegistrar($this->deployService, $this->invalidator);
        $this->restorer = $restorer ?? new MasterVersionRestorer($this->databases, $this->provisioner, $this->store, $this->verifier);
        $this->resetState();
    }

    // ---- 排他・実行記録 ----

    /**
     * ロックを取り、実行記録（kind）を running で作って $body を実行する。成功したら succeeded・done に直し、失敗したら failed にする
     *
     * $body は `['response' => 応答, 'run' => 実行記録に足す列]` を返す。`run_id` は応答に足す。
     *
     * @param  Closure(): array{response: array<string, mixed>, run?: array<string, mixed>}  $body
     * @param  array<string, mixed>  $createExtra  実行記録の作成時に足す列（build の mode）
     * @return array<string, mixed>
     *
     * @throws MasterDeployRunException
     */
    protected function runLocked(string $kind, ?int $admAccountId, ?int $deployKey, Closure $body, array $createExtra = []): array
    {
        try {
            $acquired = $this->lock->acquire();
        } catch (Throwable $e) {
            Log::error('マスターデプロイのロック取得でエラー', ['exception' => $e, 'kind' => $kind]);
            throw new MasterDeployRunException(MasterDeployRunException::INTERNAL_ERROR, 'ロックの取得でエラーが発生しました。ログの詳細を確認してください。', 500, previous: $e);
        }
        if (! $acquired) {
            // 実行記録は作らない（ロックが無く、古い running を判断できないため）
            throw $this->locked();
        }

        $this->resetState();
        try {
            $this->run = new MasterDeployRun($this->runRecord->create($kind, $admAccountId, $deployKey, $createExtra), $this->runRecord, $this->databases);
            $out = $body();
            $this->runRecord->update($this->run->id, [
                ...($out['run'] ?? []),
                'status' => 'succeeded',
                'phase' => 'done',
                'summary' => $this->run->encodeSummary(),
                'finished_at' => $this->runRecord->nowString(),
            ], false);
            $out['response']['run_id'] = $this->run->id;

            return $out['response'];
        } catch (MasterDeployRunException $e) {
            $this->failRun($e);
            throw $e->withRunId($this->run->id);
        } catch (Throwable $e) {
            Log::error("マスターデプロイ（{$kind}）で想定外のエラー", ['exception' => $e, 'run_id' => $this->run->id]);
            $error = new MasterDeployRunException(MasterDeployRunException::INTERNAL_ERROR, '想定外のエラーが発生しました。ログの詳細を確認してください。', 500, previous: $e);
            $this->failRun($error);
            throw $error->withRunId($this->run->id);
        } finally {
            $this->cleanupTempDirs();
            $this->releaseLock();
        }
    }

    protected function locked(): MasterDeployRunException
    {
        return new MasterDeployRunException(MasterDeployRunException::DEPLOY_LOCKED, '他のデプロイが実行中です。しばらくしてからもう一度実行してください。', 409);
    }

    /**
     * ロックだけ取って $body を実行する（実行記録は作らない。dry_run と、自分で実行記録を書く ResolveUnknown が使う）。一時の DB・作業ディレクトリは必ず片付ける
     *
     * @template T
     *
     * @param  Closure(): T  $body
     * @return T
     */
    protected function withLockOnly(Closure $body): mixed
    {
        try {
            $acquired = $this->lock->acquire();
        } catch (Throwable $e) {
            throw new MasterDeployRunException(MasterDeployRunException::INTERNAL_ERROR, 'ロックの取得でエラーが発生しました。ログの詳細を確認してください。', 500, previous: $e);
        }
        if (! $acquired) {
            throw $this->locked();
        }
        $this->resetState();
        try {
            return $body();
        } finally {
            $this->run->dropAllCreated();
            $this->cleanupTempDirs();
            $this->releaseLock();
        }
    }

    protected function resetState(): void
    {
        $this->run = new MasterDeployRun(null, $this->runRecord, $this->databases);
    }

    private function releaseLock(): void
    {
        try {
            $this->lock->release();
        } catch (Throwable $e) {
            Log::error('マスターデプロイのロックの解放に失敗', ['exception' => $e]);
        }
    }

    protected function phase(string $phase): void
    {
        $this->run->phase($phase);
    }

    /**
     * 失敗の後始末: この run が作った DB だけを DROP し（COMMIT の成否が不明なときは版の DB を残す。作業用 DB は常に捨てる）、失敗を実行記録に残す
     */
    private function failRun(MasterDeployRunException $e): void
    {
        $this->run->dropForFailure();
        if ($this->run->id === null) {
            return;
        }
        $this->run->absorbFailureExtra($e->extra);
        $this->runRecord->update($this->run->id, [
            'status' => 'failed',
            'error_code' => $e->errorCode,
            'error_message' => $e->getMessage(),
            'summary' => $this->run->encodeSummary(),
            'finished_at' => $this->runRecord->nowString(),
        ], false);
    }

    /**
     * 作る直前に DB 名を記録する（summary.created_database_list）。作業用 DB（`$work`）は summary.work_database にも書く
     */
    protected function recordCreated(string $name, bool $work = false): void
    {
        $this->run->recordCreated($name, $work);
    }

    /**
     * この run が作った DB を捨てて一覧から外す（失敗しても握る。残った名前は孤児掃除の対象）
     */
    protected function dropCreated(string $name): void
    {
        $this->run->dropCreated($name);
    }

    /** 一覧から外すだけ（DROP しない。sys が指す DB になったものを、以後の失敗で消さないため。6.6 の手順 4） */
    protected function forgetCreated(string $name): void
    {
        $this->run->forgetCreated($name);
    }

    protected function fromKeyException(MasterDeployKeyException $e): MasterDeployRunException
    {
        return new MasterDeployRunException($e->errorCode, $e->getMessage(), $e->httpStatus, previous: $e);
    }

    // ---- 作業ディレクトリ ----

    protected function newTempDir(): string
    {
        return $this->run->newTempDir();
    }

    private function cleanupTempDirs(): void
    {
        $this->run->cleanupTempDirs();
    }

    // ---- 版の DB（version_db。db.md 6.6。作成・復元の手順は MasterVersionRestorer） ----

    /** 版の DB を作る直前の記録（mst_database を実行記録へ書き、created に入れる） */
    protected function beginCreate(string $name): void
    {
        $this->run->beginCreate($name);
    }

    // ---- 版の DB の確定（build・録画用の再出力が共有。db.md 6.6） ----

    /**
     * 登録してよい版の DB がある状態にする
     *
     * 1. 既存の master があり、その DB が使える（dropped でない・実在・スキーマ版が基底と一致・往復検査が合う）→ 新しく作らず使う（R1）
     * 2. 同じ名前の DB が既にある → sys に行があれば mst_database_collision（hash が違う・使えない旧 DB は手動で確認）。行が無い孤児は
     *    中身（スキーマ版・往復検査）が成果物と一致すれば採用（この run が作ったものではないので created に入れない）、違えば collision
     * 3. 上以外 → 新しく作る（作る直前に実行記録へ名前を書く）。作業用 DB から INSERT SELECT し、往復検査をかける
     *
     * @param  array{hash: string, schema_fingerprint: string, data_table_list: list<array{name: string, row_count: int, data_sha256: string}>}  $built
     * @return array{name: string, reused: bool, restored: bool}
     */
    protected function ensureVersionDatabase(int $deployKey, array $built, string $work): array
    {
        $baseFingerprint = $this->databases->inspector->schemaFingerprint($this->databases->connection(), $this->databases->naming->baseDatabase());
        $existing = DB::connection('system')->table('sys_deploy_master')->where('deploy_key', $deployKey)->where('hash', $built['hash'])->first();

        $restored = false;
        if ($existing !== null) {
            if ($this->provisioner->isUsable($existing, $built['data_table_list'], $baseFingerprint)) {
                return ['name' => (string) $existing->mst_database, 'reused' => true, 'restored' => false];
            }
            $restored = true;
        }

        // build の採用は「sys に行が無い孤児」だけ（行があれば collision）なので、採用してよい行 id は null
        $created = $this->provisioner->provision(
            $this->databases->naming->versionName($deployKey, $built['hash']),
            $built['schema_fingerprint'],
            $built['data_table_list'],
            null,
            fn (string $n) => $this->databases->rows->copyRows($this->databases->connection(), $work, $n),
            $this->beginCreate(...),
        );

        return ['name' => $created['name'], 'reused' => $created['adopted'], 'restored' => $restored];
    }
}
