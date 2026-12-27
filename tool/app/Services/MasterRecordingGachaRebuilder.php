<?php

namespace App\Services;

use App\Exceptions\MasterDeployKeyException;
use App\Exceptions\MasterDeployRunException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * 録画用の版（deploy_key = 7777777777）の配信ファイルを、ガチャの mst 8 表を含めて出し直す（人の決定。2026-12-27。db.md 11.2）
 *
 * 版の DB は作成後に書き換えず、hash は内容から決まる（db.md 4・6.5）ので、**新しい版を作って登録する**:
 * 現在の録画用の版の DB（ガチャ以外の表は build 由来のまま）を作業用 DB に写し、ガチャの 8 表の `rec_gacha_` の行を入れ替え、
 * 成果物（配信 SQLite・manifest.json）を作り、版の DB を確定し、sys に start_at = 現在で登録する。古い録画用の版は残す（掃除は別）。
 * 内容が同じなら hash も同じなので、新しい版は作らず既存の版に切り替え行を足すだけになる（冪等）。
 *
 * 順序・排他・失敗時の DROP は MasterBuildRunner と同じ部品（基底の runLocked・ensureVersionDatabase・MasterArtifactBuilder・MasterArtifactPlacer・
 * MasterSysRegistrar）を使う。違うのは、読む元がシートではなく「現在の録画用の版の DB + 渡されたガチャの行」であること。
 * 成果物を置いて版の DB を確定した後にだけ sys に登録する（登録前に失敗したら、この run が作った DB だけを DROP する）。
 *
 * 環境ガード: role = build・固定キー 7777777777（MASTER_DEPLOY_FIXED_KEY）・本番/staging 以外（MasterDeployKeyPolicy の fixed_key_forbidden_envs）。
 * start_at が未来の切り替え行（予約済みの版）があると登録しない（予約の版が start_at に達すると録画用が無効になるため。RecordingDeploySeeder と同じ判断）。
 */
class MasterRecordingGachaRebuilder extends MasterDeployOperation
{
    public const DEPLOY_KEY = 7777777777;

    /** 作る版の元: 現在の録画用の版の DB（既定） */
    public const SOURCE_RECORDING = 'recording';

    /** 作る版の元: 基底の master DB（make seed で入る内容。シートを使わない。人の決定 2026-12-27・db.md 11.2・仮置き） */
    public const SOURCE_BASE = 'base';

    /** 入れ替える行の id の接頭辞（api の RecordingGachaMasterSeeder::ID_PREFIX と同じ） */
    public const ID_PREFIX = 'rec_gacha_';

    /**
     * 入れ替える表（子から親の順。削除はこの順、挿入は逆順）と、接頭辞で絞る列
     *
     * @var array<string, string>
     */
    public const TABLES = [
        'mst_gacha_step_bonus_content' => 'mst_gacha_step_bonus_id',
        'mst_gacha_step_bonus' => 'mst_gacha_step_id',
        'mst_gacha_step' => 'mst_gacha_id',
        'mst_gacha_prize' => 'mst_gacha_id',
        'mst_gacha_rarity_rate' => 'mst_gacha_id',
        'mst_gacha_cost' => 'mst_gacha_id',
        'mst_gacha__l10n' => 'mst_gacha_id',
        'mst_gacha' => 'id',
    ];

    private readonly MasterDeployKeyPolicy $policy;

    private readonly MasterArtifactBuilder $builder;

    private readonly MasterArtifactPlacer $placer;

    public function __construct(
        ?MasterDeployKeyPolicy $policy = null,
        ?MasterDeployLock $lock = null,
        ?MasterVersionDatabase $databases = null,
        ?MasterArtifactStore $store = null,
        ?MasterCacheInvalidator $invalidator = null,
    ) {
        $this->policy = $policy ?? MasterDeployKeyPolicy::fromConfig();
        $databases ??= new MasterVersionDatabase;
        $this->builder = new MasterArtifactBuilder($databases, new MasterDataExporter);
        parent::__construct($lock, $databases, $invalidator, $store);
        $this->placer = new MasterArtifactPlacer($this->store);
    }

    /**
     * 録画用の版を出し直す
     *
     * @param  array<string, list<array<string, mixed>>>  $rows  ガチャの 8 表の行（表名 => 行の一覧。全行が `rec_gacha_` の id・deploy_key = 7777777777）
     * @param  array{dry_run?: bool, source?: string}  $options  dry_run は検査だけ（ロック・DB・ストレージ・sys を使わない）。
     *                                                           source は `recording`（既定。現在の録画用の版の DB）か `base`（基底の master DB。シート不要）
     *                                                           基底が無い・mst 表が無い・ガチャの 8 表が無いときは、例外にせず status = skipped で理由を返す（何も作らない）
     * @return array<string, mixed>
     *
     * @throws MasterDeployRunException
     */
    public function run(array $rows, array $options = []): array
    {
        if (config('master_deploy.role') !== 'build') {
            throw new MasterDeployRunException(
                MasterDeployRunException::ROLE_FORBIDDEN,
                'この環境（role='.(string) config('master_deploy.role').'）では録画用の版を作れません（build の環境だけ）。',
                403,
            );
        }
        try {
            $target = $this->policy->resolveBuildKey();
        } catch (MasterDeployKeyException $e) {
            throw $this->fromKeyException($e);
        }
        if ($target['mode'] !== 'fixed' || $target['deploy_key'] !== self::DEPLOY_KEY) {
            throw new MasterDeployRunException(
                MasterDeployRunException::DEPLOY_KEY_MISMATCH,
                'MASTER_DEPLOY_FIXED_KEY='.self::DEPLOY_KEY.' の環境だけで実行できます（今の T: '.$target['deploy_key'].'）。',
                422,
            );
        }
        $this->databases->naming->assertConfiguration();
        $rows = $this->validateRows($rows);
        $rowCount = array_map('count', $rows);
        $sourceKind = (string) ($options['source'] ?? self::SOURCE_RECORDING);
        if (! in_array($sourceKind, [self::SOURCE_RECORDING, self::SOURCE_BASE], true)) {
            throw new MasterDeployRunException(MasterDeployRunException::RECORDING_ROWS_INVALID, "source は recording か base にしてください（{$sourceKind}）。", 422);
        }
        $fromBase = $sourceKind === self::SOURCE_BASE;
        if ($fromBase && ($reason = $this->baseUnusableReason()) !== null) {
            return ['status' => 'skipped', 'message' => $reason, 'dry_run' => (bool) ($options['dry_run'] ?? false), 'run_id' => null, 'source' => ['kind' => self::SOURCE_BASE, 'mst_database' => $this->databases->naming->baseDatabase()]];
        }

        if ((bool) ($options['dry_run'] ?? false)) {
            if ($fromBase) {
                return [
                    'status' => 'success',
                    'message' => 'dry_run: 検査だけを行いました（作る版の元: 基底の master DB '.$this->databases->naming->baseDatabase().'）。',
                    'dry_run' => true,
                    'run_id' => null,
                    'source' => ['kind' => self::SOURCE_BASE, 'mst_database' => $this->databases->naming->baseDatabase()],
                    'gacha_rows' => $rowCount,
                ];
            }
            $source = $this->findSource();

            return [
                'status' => 'success',
                'message' => 'dry_run: 検査だけを行いました（作る版の元: '.$source->mst_database.'）。',
                'dry_run' => true,
                'run_id' => null,
                'source' => ['sys_deploy_master_id' => (int) $source->id, 'hash' => (string) $source->hash, 'mst_database' => (string) $source->mst_database],
                'gacha_rows' => $rowCount,
            ];
        }

        return $this->runLocked('build', null, self::DEPLOY_KEY, function () use ($rows, $rowCount, $fromBase): array {
            $source = null;
            if ($fromBase) {
                $this->assertNoScheduledDeploy();
                $readFrom = $this->databases->naming->baseDatabase();
            } else {
                $source = $this->findSource();
                $this->assertNoScheduledDeploy();
                $baseFingerprint = $this->databases->inspector->schemaFingerprint($this->databases->connection(), $this->databases->naming->baseDatabase());
                $sourceManifest = $this->store->manifest((string) $source->artifact_dir);
                if (! $this->restorer->isUsable($source, $sourceManifest, $baseFingerprint)) {
                    throw new MasterDeployRunException(
                        MasterDeployRunException::SCHEMA_MISMATCH,
                        '現在の録画用の版の DB（'.$source->mst_database.'）が使えません（掃除済み・実在しない・スキーマ版が基底 DB と違う・内容が成果物と合わない）。'
                        .'シートを使える環境で MASTER_DEPLOY_FIXED_KEY='.self::DEPLOY_KEY.' の build を行い直すか、--source=base で基底の master DB から作ってください。',
                        409,
                    );
                }
                $readFrom = (string) $source->mst_database;
            }
            $sourceInfo = $source === null
                ? ['kind' => self::SOURCE_BASE, 'mst_database' => $readFrom]
                : ['kind' => self::SOURCE_RECORDING, 'sys_deploy_master_id' => (int) $source->id, 'hash' => (string) $source->hash, 'mst_database' => (string) $source->mst_database];

            // work_db: 現在の録画用の版の行を作業用 DB に写し、ガチャの 8 表の rec_gacha_ の行を入れ替える
            $this->run->phase('work_db');
            $work = $this->databases->naming->workName();
            $this->recordCreated($work, true);
            $this->databases->createFromBase($work);
            try {
                $this->databases->rows->copyRows($this->databases->connection(), $readFrom, $work);
                $this->replaceGachaRows($work, $rows);
            } catch (Throwable $e) {
                Log::error('録画用の版の作業用 DB への投入に失敗', ['exception' => $e]);
                throw new MasterDeployRunException(MasterDeployRunException::LOAD_FAILED, '作業用 DB への投入に失敗しました: '.MasterErrorMessage::safeMessage($e), 500, previous: $e);
            }

            // artifact: 作業用 DB から成果物をローカルの作業ディレクトリに作る（hash の確定）
            $this->run->phase('artifact');
            $localDir = $this->newTempDir();
            try {
                $built = $this->builder->build($work, self::DEPLOY_KEY, $localDir, [], [
                    'built_env' => (string) config('app.env'),
                    'built_at' => now()->utc()->format('Y-m-d H:i:s'),
                    'source_kind' => 'build',
                ]);
            } catch (JsonException $e) {
                throw new MasterDeployRunException(MasterDeployRunException::LOAD_FAILED, '成果物の行データを書けません（不正な UTF-8 など）: '.MasterErrorMessage::safeMessage($e), 500, previous: $e);
            } catch (Throwable $e) {
                Log::error('マスターの成果物の書き出しに失敗', ['exception' => $e]);
                throw new MasterDeployRunException(
                    MasterDeployRunException::EXPORT_FAILED,
                    '成果物（行データ・配信 SQLite・schema.json・マニフェスト）の書き出しに失敗しました: '.MasterErrorMessage::safeMessage($e),
                    500,
                    previous: $e,
                );
            }
            $this->runRecord->update($this->run->id, [
                'master_hash' => $built['hash'],
                'artifact_dir' => $built['artifact_dir'],
                'schema_fingerprint' => $built['schema_fingerprint'],
                'summary' => $this->run->encodeSummary(),
            ], true);

            // version_db: 版の DB を確定する。作業用 DB はここで捨てる
            $this->run->phase('version_db');
            $version = $this->ensureVersionDatabase(self::DEPLOY_KEY, $built, $work);
            $this->dropCreated($work);
            $this->runRecord->update($this->run->id, ['mst_database' => $version['name'], 'summary' => $this->run->encodeSummary()], true);

            // store: 成果物を置く（manifest.json は最後）。ここまで成功してから sys に登録する
            $this->run->phase('store');
            $artifact = $this->placer->place($built['artifact_dir'], $built['hash'], $built['tables'], $localDir);

            // register: sys に 1 トランザクションで登録する（start_at = 現在。録画用の版は本物の版より後に作る決定どおり）
            $this->run->phase('register');
            $registration = $this->sysRegistrar->register(runId: $this->run->id, onUnknown: function (): void {
                $this->run->keepDatabases();
            }, input: [
                'deploy_key' => self::DEPLOY_KEY,
                'hash' => $built['hash'],
                'artifact_dir' => $built['artifact_dir'],
                'schema_fingerprint' => $built['schema_fingerprint'],
                'mst_database' => $version['name'],
                'mode' => 'fixed',
                'restored' => $version['restored'],
                'start_at' => now()->utc()->format('Y-m-d H:i:s'),
                'start_at_explicit' => false,
                'table_count' => count($built['data_table_list']),
                'file_size' => array_sum(array_column($artifact['tables'], 'file_size')),
                'tables' => $artifact['tables'],
            ]);
            $warningList = $registration['warning_list'];

            $cache = $this->sysRegistrar->forgetSchedule();
            if (! $cache['invalidated']) {
                $warningList[] = $this->sysRegistrar->cacheWarning();
            }
            $this->run->put('warning_list', $warningList);
            $this->run->put('cache_invalidated', $cache['invalidated']);
            $this->run->put('database_reused', $version['reused']);

            $response = [
                'status' => 'success',
                'message' => $registration['is_new']
                    ? '録画用の新しい版を登録しました（deploy_key='.self::DEPLOY_KEY.'）。古い録画用の版は残しています。'
                    : '同じ内容の録画用の版が既にあるため、既存の版を再利用して新しい切り替え行を足しました（deploy_key='.self::DEPLOY_KEY.'）。',
                'dry_run' => false,
                'run_id' => $this->run->id,
                'source' => $sourceInfo,
                'deploy' => [
                    'deploy_key' => self::DEPLOY_KEY,
                    'hash' => $built['hash'],
                    'artifact_dir' => $built['artifact_dir'],
                    'mst_database' => $registration['mst_database'],
                    'sys_deploy_master_id' => $registration['sys_deploy_master_id'],
                    'sys_deploy_id' => $registration['sys_deploy_id'],
                    'start_at' => $registration['start_at'],
                    'is_new' => $registration['is_new'],
                    'database_reused' => $version['reused'],
                ],
                'gacha_rows' => $rowCount,
                'artifact' => [
                    'file_count' => count($artifact['tables']),
                    'file_size' => array_sum(array_column($artifact['tables'], 'file_size')),
                    'reused' => $artifact['reused'],
                    'file_list' => array_values(array_map(static fn (array $t): string => $t['file_name'], $artifact['tables'])),
                ],
                'warning_list' => $warningList,
                'cache' => ['invalidated' => $cache['invalidated']],
            ];

            return ['response' => $response, 'run' => [
                'deploy_key' => self::DEPLOY_KEY,
                'start_at' => $registration['start_at'],
                'sys_deploy_master_id' => $registration['sys_deploy_master_id'],
                'sys_deploy_id' => $registration['sys_deploy_id'],
                'is_new' => $registration['is_new'],
                'mst_database' => $registration['mst_database'],
            ]];
        }, ['mode' => 'fixed']);
    }

    /**
     * 渡された行の検査（DB に触れない）。8 表以外の表・接頭辞の無い id・deploy_key の違う行・列名の不正は受けない
     *
     * @param  array<string, mixed>  $rows
     * @return array<string, list<array<string, mixed>>> 8 表すべてを持つ形（無い表は空）
     *
     * @throws MasterDeployRunException recording_rows_invalid
     */
    private function validateRows(array $rows): array
    {
        $fail = static fn (string $message): MasterDeployRunException => new MasterDeployRunException(MasterDeployRunException::RECORDING_ROWS_INVALID, 'ガチャの行の入力が不正です: '.$message, 422);

        $unknown = array_diff(array_keys($rows), array_keys(self::TABLES));
        if ($unknown !== []) {
            throw $fail('対象外の表があります（'.implode('・', $unknown).'）');
        }
        $result = [];
        foreach (self::TABLES as $table => $column) {
            $list = $rows[$table] ?? [];
            if (! is_array($list) || ! array_is_list($list)) {
                throw $fail("{$table} は行の配列にしてください");
            }
            foreach ($list as $index => $row) {
                if (! is_array($row) || $row === []) {
                    throw $fail("{$table}[{$index}] が行（列名 => 値）ではありません");
                }
                foreach (array_keys($row) as $name) {
                    if (! is_string($name) || preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                        throw $fail("{$table}[{$index}] の列名が不正です");
                    }
                }
                if (! isset($row[$column]) || ! is_string($row[$column]) || ! str_starts_with($row[$column], self::ID_PREFIX)) {
                    throw $fail("{$table}[{$index}] の {$column} が接頭辞 ".self::ID_PREFIX.' で始まりません');
                }
                if ((int) ($row['deploy_key'] ?? 0) !== self::DEPLOY_KEY) {
                    throw $fail("{$table}[{$index}] の deploy_key が ".self::DEPLOY_KEY.' ではありません');
                }
            }
            $result[$table] = $list;
        }
        if ($result['mst_gacha'] === []) {
            throw $fail('mst_gacha の行がありません');
        }

        return $result;
    }

    /**
     * 基底の master DB から作れない理由（作れるなら null。DB を変えない）
     */
    private function baseUnusableReason(): ?string
    {
        $base = $this->databases->naming->baseDatabase();
        if (! $this->databases->databaseExists($base)) {
            return "基底の master DB（{$base}）がありません。make migrate・make seed で作ってから実行してください（何も作っていません）。";
        }
        $tables = $this->databases->inspector->listTables($this->databases->connection(), $base);
        if ($tables === []) {
            return "基底の master DB（{$base}）に mst_ の表がありません。make migrate・make seed で作ってから実行してください（何も作っていません）。";
        }
        $missing = array_values(array_diff(array_keys(self::TABLES), $tables));
        if ($missing !== []) {
            return "基底の master DB（{$base}）にガチャの表がありません（".implode('・', $missing).'）。make migrate を流してから実行してください（何も作っていません）。';
        }

        return null;
    }

    /**
     * 現在の録画用の版（deploy_key = 7777777777 の sys_deploy_master のうち id 最大。掃除済みでないもの）
     *
     * @throws MasterDeployRunException artifact_not_found
     */
    private function findSource(): object
    {
        $source = DB::connection('system')->table('sys_deploy_master')
            ->where('deploy_key', self::DEPLOY_KEY)->whereNull('mst_dropped_at')->orderByDesc('id')->first();
        if ($source === null) {
            throw new MasterDeployRunException(
                MasterDeployRunException::ARTIFACT_NOT_FOUND,
                '元になる録画用の版（deploy_key='.self::DEPLOY_KEY.'）が sys にありません。シートを使える環境で MASTER_DEPLOY_FIXED_KEY='.self::DEPLOY_KEY.' の build を先に行ってください。',
                404,
            );
        }

        return $source;
    }

    /**
     * start_at が未来の切り替え行（予約済みの版）があれば止める
     *
     * @throws MasterDeployRunException
     */
    private function assertNoScheduledDeploy(): void
    {
        if (DB::connection('system')->table('sys_deploy')->where('start_at', '>', now()->utc()->format('Y-m-d H:i:s'))->exists()) {
            throw new MasterDeployRunException(
                MasterDeployRunException::ROLLBACK_BLOCKED_BY_SCHEDULED,
                'start_at が未来の切り替え行（予約済みの版）があるため、録画用の版は登録しません（予約の版が start_at に達すると録画用が無効になるため）。予約を取り消すか、到達してからやり直してください。',
                409,
            );
        }
    }

    /**
     * 作業用 DB のガチャの 8 表の `rec_gacha_` の行を、渡された行に入れ替える（他の行は触らない）。1 つのトランザクション
     *
     * @param  array<string, list<array<string, mixed>>>  $rows
     */
    private function replaceGachaRows(string $work, array $rows): void
    {
        $connection = $this->databases->connection();
        $like = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], self::ID_PREFIX).'%';
        $connection->transaction(function () use ($connection, $work, $rows, $like): void {
            foreach (self::TABLES as $table => $column) {
                $connection->table($work.'.'.$table)->where($column, 'like', $like)->delete();
            }
            foreach (array_reverse(array_keys(self::TABLES)) as $table) {
                foreach (array_chunk($rows[$table], 200) as $chunk) {
                    $connection->table($work.'.'.$table)->insert($chunk);
                }
            }
        });
    }
}
