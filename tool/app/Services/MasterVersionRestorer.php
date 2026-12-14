<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Closure;
use Throwable;

/**
 * 登録済みの master の版の DB を使える状態にする手順（版の復元。db.md 4.8・6.6）
 *
 * 既存の DB が使えるかを確かめ、使えなければ自環境のストレージの成果物から版の DB を作り直す。
 * 状態を持たない（`created`・`runId`・一時ディレクトリなどは MasterDeployOperation が持ち、必要な操作は Closure で受ける）。
 * sys の更新・`created` の整理（forgetCreated・dropCreated）は呼び出し側が行う。
 *
 * - rollback・activate: `ensureUsable`（包み直さず、呼び出し側が渡す例外コードで投げる）
 * - import の I5（参照版 A の復元）: 例外の包み直し・sys の更新・DROP は MasterImportRunner に残し、判定・検証・DB の作成だけここを使う
 */
class MasterVersionRestorer
{
    public function __construct(
        private readonly MasterVersionDatabase $databases,
        private readonly MasterVersionDatabaseProvisioner $provisioner,
        private readonly MasterArtifactStore $store,
        private readonly MasterArtifactVerifier $verifier,
    ) {}

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<array{name: string, row_count: int, data_sha256: string}>
     */
    public function manifestTables(array $manifest): array
    {
        return array_map(static fn (array $t): array => ['name' => (string) $t['name'], 'row_count' => (int) $t['row_count'], 'data_sha256' => (string) $t['data_sha256']], (array) ($manifest['tables'] ?? []));
    }

    /**
     * master の版の DB が使えるか（成果物の manifest が無いときは、往復検査を省く）
     *
     * @param  array<string, mixed>|null  $manifest
     */
    public function isUsable(object $master, ?array $manifest, string $baseFingerprint): bool
    {
        return $this->provisioner->isUsable($master, $manifest === null ? null : $this->manifestTables($manifest), $baseFingerprint);
    }

    /**
     * master の成果物（自環境のストレージ）を検証する（I1〜I3 のうち manifest・hash・各ファイル）
     *
     * @return array<string, mixed> 検証済みの manifest
     *
     * @throws MasterDeployRunException
     */
    public function verifyArtifact(object $master): array
    {
        return $this->verifier->verify($this->store->disk(), (string) $master->artifact_dir, (string) $master->artifact_dir, false);
    }

    /**
     * 版の DB を新しく用意する（既存の使える DB が無いとき。6.6 の 3）
     *
     * - 同じ名前の DB が既にある → sys の行が無い、またはこの master の行なら、中身（スキーマ版・往復検査）が成果物と一致するときだけ採用
     *   （この run が作ったものではないので created に入れない）。違えば mst_database_collision（触らない）
     * - 無ければ作る（作る直前に `$beforeCreate` を呼ぶ）。成果物の行データ（NDJSON）を投入して往復検査をかける（合わなければ load_failed）
     *
     * @param  array<string, mixed>  $manifest
     * @param  string  $localDir  成果物のローカルのコピー
     * @param  Closure(string): void  $beforeCreate  作る直前に名前を受ける（実行記録へ書き、created に入れる基底の beginCreate）
     * @param  string|null  $temporaryName  dry run の一時の DB 名（作業用と同じ命名）。指定時は名前の衝突・採用の判定をせず、必ず新しく作る
     * @return array{name: string, adopted: bool}
     *
     * @throws MasterDeployRunException
     */
    public function createVersionDatabase(array $manifest, string $localDir, ?object $existingMaster, Closure $beforeCreate, ?string $temporaryName = null): array
    {
        $name = $temporaryName ?? $this->databases->naming->versionName((int) $manifest['deploy_key'], (string) $manifest['hash']);
        $tables = $this->manifestTables($manifest);

        return $this->provisioner->provision(
            $name,
            (string) $manifest['schema_fingerprint'],
            $tables,
            $existingMaster === null ? null : (int) $existingMaster->id,
            fn (string $n) => $this->databases->rows->loadNdjson($this->databases->connection(), $n, $localDir, $tables),
            $beforeCreate,
            $temporaryName !== null,
        );
    }

    /**
     * 登録済みの master の版の DB を使える状態にする（rollback・activate。成果物が使えるなら復元する）
     *
     * DB が使える → そのまま。使えない → 自環境のストレージの成果物から復元する（先に成果物のスキーマ版が基底と一致するかを見る。I3 と同じ）。
     * 成果物が無い・復元できない → unavailable（`$unavailableCode`）。スキーマ版が合わない → `$schemaMismatchCode`。
     * 復元したときは **sys の更新はしない**（呼び出し側が登録の同じトランザクションで mst_database・mst_dropped_at を更新する）
     *
     * @param  bool  $dryRun  true のときは DB を作らず、復元が要る・できるかだけを調べる
     * @param  Closure(string): void  $phase  実行記録の phase を更新する（復元で DB を作る直前に 'version_db' で呼ぶ）
     * @param  Closure(): string  $newTempDir  run の終わりに消す作業ディレクトリを作る
     * @param  Closure(string): void  $beforeCreate  DB を作る直前に名前を受ける（基底の beginCreate）
     * @return array{restored: bool, mst_database: string, schema_fingerprint: string}
     *
     * @throws MasterDeployRunException
     */
    public function ensureUsable(object $master, string $unavailableCode, string $schemaMismatchCode, bool $dryRun, Closure $phase, Closure $newTempDir, Closure $beforeCreate): array
    {
        $baseFingerprint = $this->databases->inspector->schemaFingerprint($this->databases->connection(), $this->databases->naming->baseDatabase());
        $manifest = $this->store->manifest((string) $master->artifact_dir);
        if ($this->isUsable($master, $manifest, $baseFingerprint)) {
            return ['restored' => false, 'mst_database' => (string) $master->mst_database, 'schema_fingerprint' => $baseFingerprint];
        }

        if ($manifest === null) {
            throw new MasterDeployRunException($unavailableCode, "版の DB が使えず、成果物（{$master->artifact_dir}）も無いため復元できません。", 422);
        }
        try {
            $verified = $this->verifyArtifact($master);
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

        $phase('version_db');
        $localDir = $newTempDir();
        try {
            $this->store->pull((string) $master->artifact_dir, $localDir);
        } catch (Throwable $e) {
            throw new MasterDeployRunException($unavailableCode, '成果物の読み込みに失敗したため復元できません: '.MasterErrorMessage::safeMessage($e), 422, previous: $e);
        }
        $created = $this->createVersionDatabase($verified, $localDir, $master, $beforeCreate);

        return ['restored' => true, 'mst_database' => $created['name'], 'schema_fingerprint' => $baseFingerprint];
    }
}
