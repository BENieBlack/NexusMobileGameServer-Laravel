<?php

namespace App\Services;

use App\Exceptions\MasterDeployKeyException;
use App\Exceptions\MasterDeployRunException;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

    /** @var list<string> この run が新規に作った DB 名（失敗時の DROP の対象。db.md 4.7） */
    protected array $created = [];

    /** @var array<string, mixed> 実行記録の summary */
    protected array $summary = [];

    protected ?int $runId = null;

    /** true なら失敗時に版の DB を DROP しない（sys の COMMIT の成否が不明。db.md 4.7） */
    protected bool $keepDatabases = false;

    /** 作業用 DB の名前（build だけ。sys が指さないので、keepDatabases でも失敗時に捨てる） */
    protected ?string $workDatabase = null;

    /** @var list<string> run の終わりに消す作業ディレクトリ */
    private array $tempDirs = [];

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
            $this->runId = $this->runRecord->create($kind, $admAccountId, $deployKey, $createExtra);
            $out = $body();
            $this->runRecord->update($this->runId, [
                ...($out['run'] ?? []),
                'status' => 'succeeded',
                'phase' => 'done',
                'summary' => $this->runRecord->encodeSummary($this->summary, $this->created),
                'finished_at' => $this->runRecord->nowString(),
            ], false);
            $out['response']['run_id'] = $this->runId;

            return $out['response'];
        } catch (MasterDeployRunException $e) {
            $this->failRun($e);
            throw $e->withRunId($this->runId);
        } catch (Throwable $e) {
            Log::error("マスターデプロイ（{$kind}）で想定外のエラー", ['exception' => $e, 'run_id' => $this->runId]);
            $error = new MasterDeployRunException(MasterDeployRunException::INTERNAL_ERROR, '想定外のエラーが発生しました。ログの詳細を確認してください。', 500, previous: $e);
            $this->failRun($error);
            throw $error->withRunId($this->runId);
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
     * 実行記録を作らずにロックだけ取って $body を実行する（dry_run）。一時の DB・作業ディレクトリは必ず片付ける
     *
     * @template T
     *
     * @param  Closure(): T  $body
     * @return T
     */
    protected function withLockNoRecord(Closure $body): mixed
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
            foreach ($this->created as $name) {
                $this->dropCreated($name);
            }
            $this->cleanupTempDirs();
            $this->releaseLock();
        }
    }

    protected function resetState(): void
    {
        $this->created = [];
        $this->summary = [];
        $this->runId = null;
        $this->keepDatabases = false;
        $this->workDatabase = null;
        $this->tempDirs = [];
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
        $this->runRecord->update($this->runId, ['phase' => $phase], true);
    }

    /**
     * 失敗の後始末: この run が作った DB だけを DROP し（COMMIT の成否が不明なときは版の DB を残す。作業用 DB は常に捨てる）、失敗を実行記録に残す
     */
    private function failRun(MasterDeployRunException $e): void
    {
        foreach ($this->created as $name) {
            if ($this->keepDatabases && $name !== $this->workDatabase) {
                continue;
            }
            $this->dropCreated($name);
        }
        if ($this->runId === null) {
            return;
        }
        foreach (['error_total', 'error_count_by_code', 'changed_deploy_key_list'] as $key) {
            if (isset($e->extra[$key])) {
                $this->summary[$key] = $e->extra[$key];
            }
        }
        $this->runRecord->update($this->runId, [
            'status' => 'failed',
            'error_code' => $e->errorCode,
            'error_message' => $e->getMessage(),
            'summary' => $this->runRecord->encodeSummary($this->summary, $this->created),
            'finished_at' => $this->runRecord->nowString(),
        ], false);
    }

    /**
     * 作る直前に DB 名を記録する（summary.created_database_list）。作業用 DB（`$work`）は summary.work_database にも書く
     */
    protected function recordCreated(string $name, bool $work = false): void
    {
        if ($work) {
            $this->workDatabase = $name;
            $this->summary['work_database'] = $name;
        }
        $this->created[] = $name;
        $this->runRecord->update($this->runId, ['summary' => $this->runRecord->encodeSummary($this->summary, $this->created)], true);
    }

    /**
     * この run が作った DB を捨てて一覧から外す（失敗しても握る。残った名前は孤児掃除の対象）
     */
    protected function dropCreated(string $name): void
    {
        try {
            $this->databases->drop($name);
            $this->created = array_values(array_filter($this->created, static fn (string $n): bool => $n !== $name));
        } catch (Throwable $e) {
            Log::warning('この run が作った DB を DROP できませんでした（孤児掃除の対象）', ['exception' => $e, 'database' => $name]);
        }
    }

    /** 一覧から外すだけ（DROP しない。sys が指す DB になったものを、以後の失敗で消さないため。6.6 の手順 4） */
    protected function forgetCreated(string $name): void
    {
        $this->created = array_values(array_filter($this->created, static fn (string $n): bool => $n !== $name));
    }

    protected function fromKeyException(MasterDeployKeyException $e): MasterDeployRunException
    {
        return new MasterDeployRunException($e->errorCode, $e->getMessage(), $e->httpStatus, previous: $e);
    }

    // ---- 作業ディレクトリ ----

    protected function newTempDir(): string
    {
        $dir = sys_get_temp_dir().'/nexus-master-'.bin2hex(random_bytes(6));
        mkdir($dir, 0755, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function cleanupTempDirs(): void
    {
        foreach ($this->tempDirs as $dir) {
            File::deleteDirectory($dir);
        }
        $this->tempDirs = [];
    }

    // ---- 版の DB（version_db。db.md 6.6） ----

    /**
     * 版の DB を新しく用意する（既存の使える DB が無いとき。6.6 の 3）
     *
     * - 同じ名前の DB が既にある → sys の行が無い、またはこの master の行なら、中身（スキーマ版・往復検査）が成果物と一致するときだけ採用
     *   （この run が作ったものではないので created に入れない）。違えば mst_database_collision（触らない）
     * - 無ければ作る（作る直前に実行記録へ名前を書く）。成果物の行データ（NDJSON）を投入して往復検査をかける（合わなければ load_failed）
     *
     * @param  array<string, mixed>  $manifest
     * @param  string  $localDir  成果物のローカルのコピー
     * @param  string|null  $temporaryName  dry run の一時の DB 名（作業用と同じ命名）。指定時は名前の衝突・採用の判定をせず、必ず新しく作る
     * @return array{name: string, adopted: bool}
     *
     * @throws MasterDeployRunException
     */
    protected function createVersionDatabase(array $manifest, string $localDir, ?object $existingMaster, ?string $temporaryName = null): array
    {
        $name = $temporaryName ?? $this->databases->naming->versionName((int) $manifest['deploy_key'], (string) $manifest['hash']);
        $tables = $this->manifestTables($manifest);

        return $this->provisioner->provision(
            $name,
            (string) $manifest['schema_fingerprint'],
            $tables,
            $existingMaster === null ? null : (int) $existingMaster->id,
            fn (string $n) => $this->databases->rows->loadNdjson($this->databases->connection(), $n, $localDir, $tables),
            $this->beginCreate(...),
            $temporaryName !== null,
        );
    }

    /** 版の DB を作る直前の記録（mst_database を実行記録へ書き、created に入れる） */
    protected function beginCreate(string $name): void
    {
        $this->runRecord->update($this->runId, ['mst_database' => $name], true);
        $this->recordCreated($name);
    }

    /**
     * 登録済みの master の版の DB を使える状態にする（rollback・activate。成果物が使えるなら復元する）
     *
     * DB が使える → そのまま。使えない → 自環境のストレージの成果物から復元する（先に成果物のスキーマ版が基底と一致するかを見る。I3 と同じ）。
     * 成果物が無い・復元できない → unavailable（`$unavailableCode`）。スキーマ版が合わない → `$schemaMismatchCode`。
     * 復元したときは **sys の更新はしない**（呼び出し側が登録の同じトランザクションで mst_database・mst_dropped_at を更新する）
     *
     * @param  bool  $dryRun  true のときは DB を作らず、復元が要る・できるかだけを調べる
     * @return array{restored: bool, mst_database: string, schema_fingerprint: string}
     *
     * @throws MasterDeployRunException
     */
    protected function ensureMasterUsable(object $master, string $unavailableCode, string $schemaMismatchCode, bool $dryRun): array
    {
        $baseFingerprint = $this->databases->inspector->schemaFingerprint($this->databases->connection(), $this->databases->naming->baseDatabase());
        $manifest = $this->store->manifest((string) $master->artifact_dir);
        $tables = $manifest === null ? null : $this->manifestTables($manifest);
        if ($this->provisioner->isUsable($master, $tables, $baseFingerprint)) {
            return ['restored' => false, 'mst_database' => (string) $master->mst_database, 'schema_fingerprint' => $baseFingerprint];
        }

        if ($manifest === null) {
            throw new MasterDeployRunException($unavailableCode, "版の DB が使えず、成果物（{$master->artifact_dir}）も無いため復元できません。", 422);
        }
        try {
            $verified = $this->verifier->verify($this->store->disk(), (string) $master->artifact_dir, (string) $master->artifact_dir, false);
        } catch (MasterDeployRunException $e) {
            throw new MasterDeployRunException($unavailableCode, '版の DB が使えず、成果物も検証に通らないため復元できません: '.$e->getMessage(), 422, previous: $e);
        }
        if ((string) $verified['schema_fingerprint'] !== $baseFingerprint) {
            throw new MasterDeployRunException(
                $schemaMismatchCode,
                'この版の成果物のスキーマ版が、自環境の基底 DB（現行のスキーマ）と一致しないため復元できません（db.md 4.8）。',
                $schemaMismatchCode === MasterDeployRunException::SCHEMA_MISMATCH ? 422 : 409,
            );
        }
        if ($dryRun) {
            return ['restored' => true, 'mst_database' => $this->databases->naming->versionName((int) $verified['deploy_key'], (string) $verified['hash']), 'schema_fingerprint' => $baseFingerprint];
        }

        $this->phase('version_db');
        $localDir = $this->newTempDir();
        try {
            $this->store->pull((string) $master->artifact_dir, $localDir);
        } catch (Throwable $e) {
            throw new MasterDeployRunException($unavailableCode, '成果物の読み込みに失敗したため復元できません: '.MasterErrorMessage::safeMessage($e), 422, previous: $e);
        }
        $created = $this->createVersionDatabase($verified, $localDir, $master);

        return ['restored' => true, 'mst_database' => $created['name'], 'schema_fingerprint' => $baseFingerprint];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<array{name: string, row_count: int, data_sha256: string}>
     */
    protected function manifestTables(array $manifest): array
    {
        return array_map(static fn (array $t): array => ['name' => (string) $t['name'], 'row_count' => (int) $t['row_count'], 'data_sha256' => (string) $t['data_sha256']], (array) ($manifest['tables'] ?? []));
    }
}
