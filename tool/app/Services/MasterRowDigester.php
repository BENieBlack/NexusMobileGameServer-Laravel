<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * 追従検出（master:finalize・master:verify-sheet。db.md 6.7 の R28）用: 現在のシートを同じ T で畳み直し、`row_digest`（deploy_key ごと）を返す
 *
 * 設計: docs/design/master-distribution/db.md 6.7
 *
 * - 作業用 DB を一時に作って捨てる（作った名前だけ DROP）。ロック・実行記録・ストレージ・sys・キャッシュは触らない（呼び出し側がロックを持つ）
 * - `MasterBuildRunner::computeRowDigest` が委譲する。`MasterFinalizeRunner` の既定の `digestProvider` もこのクラスを使う
 *   （finalize が build の Runner に依存しない）
 * - シートを読む部分（`loadMstSchema`・`readSheets`・`buildDeployKeyLookup`・`prepare`）は、いまは `MasterBuildRunner` にも同じものがある（build の
 *   `run` が使う）。`MasterSheetReader` に抜き出すときに 1 つにする（それまでは両方を同じ内容に保つ）
 */
class MasterRowDigester
{
    private readonly MasterDeployKeyPolicy $policy;

    private readonly MasterSheetValidator $validator;

    private readonly MasterImportService $importService;

    private readonly MasterVersionDatabase $databases;

    private readonly MasterArtifactBuilder $builder;

    /** @var Closure(): GoogleSpreadsheetService */
    private readonly Closure $sheetServiceFactory;

    /**
     * @param  Closure(): GoogleSpreadsheetService|null  $sheetServiceFactory  Google の認証情報が無いとコンストラクタが例外を投げるので、使うときに作る
     */
    public function __construct(
        ?MasterDeployKeyPolicy $policy = null,
        ?Closure $sheetServiceFactory = null,
        ?MasterSheetValidator $validator = null,
        ?MasterImportService $importService = null,
        ?MasterVersionDatabase $databases = null,
        ?MasterArtifactBuilder $builder = null,
    ) {
        $this->policy = $policy ?? MasterDeployKeyPolicy::fromConfig();
        $this->sheetServiceFactory = $sheetServiceFactory ?? fn (): GoogleSpreadsheetService => new GoogleSpreadsheetService;
        $this->validator = $validator ?? new MasterSheetValidator($this->policy);
        $this->importService = $importService ?? new MasterImportService;
        $this->databases = $databases ?? new MasterVersionDatabase($this->importService);
        $this->builder = $builder ?? new MasterArtifactBuilder($this->databases, new MasterDataExporter);
    }

    /**
     * 現在のシートを $deployKey（T）で畳み直し、deploy_key ごとの row_digest を返す
     *
     * @return list<array{deploy_key: int, digest: string}>
     *
     * @throws MasterDeployRunException sheet_not_configured・sheet_read_failed・sheet_invalid・load_failed・export_failed
     */
    public function compute(int $deployKey): array
    {
        $prepared = $this->prepare($deployKey);
        $work = $this->databases->workName();
        $localDir = sys_get_temp_dir().'/nexus-digest-'.bin2hex(random_bytes(6));
        try {
            $this->databases->createFromBase($work);
            try {
                $this->databases->loadFolded($work, $prepared['folded']);
            } catch (Throwable $e) {
                throw $this->loadFailed($e);
            }
            try {
                $built = $this->builder->build($work, $deployKey, $localDir, $this->buildDeployKeyLookup($prepared['folded']), [
                    'built_env' => (string) config('app.env'),
                    'built_at' => now()->utc()->format('Y-m-d H:i:s'),
                    'source_kind' => 'build',
                ]);
            } catch (JsonException $e) {
                throw $this->loadFailed($e);
            } catch (Throwable $e) {
                Log::error('追従検出の成果物の書き出しに失敗', ['exception' => $e]);
                throw new MasterDeployRunException(MasterDeployRunException::EXPORT_FAILED, '追従検出の書き出しに失敗しました: '.MasterVersionDatabase::safeMessage($e), 500, previous: $e);
            }

            return $built['row_digest_list'];
        } finally {
            File::deleteDirectory($localDir);
            try {
                $this->databases->drop($work);
            } catch (Throwable $e) {
                Log::warning('追従検出の作業用 DB を DROP できませんでした（孤児掃除の対象）', ['exception' => $e, 'database' => $work]);
            }
        }
    }

    // ---- 読む → 検証 → 畳み（MasterBuildRunner::prepare の runId = null・dryRun = false 相当） ----

    /**
     * @return array{
     *   folded: array<string, array{adopted: array<int, array<string, mixed>>, adopted_index_list: array<int, int>, input_rows: int, replaced: bool}>
     * }
     */
    private function prepare(int $deployKey): array
    {
        $schema = $this->loadMstSchema();
        $assembled = $this->readSheets($schema['columns']);

        /** @var array{tables: array<string, array{entries: array<int, array<string, mixed>>, has_deploy_key_column: bool}>, error_list?: array<int, array{code: string, sheet: string, message: string}>} $assembled */
        $validation = $this->validator->validate($assembled, $deployKey, $schema['columns'], $schema['rarity'], false);
        if ($validation['error_total'] > 0) {
            $extra = ['error_total' => $validation['error_total'], 'error_count_by_code' => $validation['error_count_by_code']];

            throw new MasterDeployRunException(
                MasterDeployRunException::SHEET_INVALID,
                "シートの検証で {$validation['error_total']} 件の問題が見つかりました（先頭 ".count($validation['error_list']).' 件を表示）。',
                422,
                $validation['error_list'],
                null,
                $extra,
            );
        }

        return [
            'folded' => MasterOverlayFolder::fold($assembled['tables'], $deployKey),
        ];
    }

    /**
     * @return array{columns: array<string, array<int, string>>, rarity: array<string, array<string, array{kind: 'enum', values: array<int, string>, nullable: bool}|array{kind: 'int', nullable: bool}>>}
     */
    private function loadMstSchema(): array
    {
        $columns = [];
        $rows = DB::connection('master')->select(
            "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'mst\\_%' ORDER BY TABLE_NAME, ORDINAL_POSITION"
        );
        foreach ($rows as $row) {
            $columns[(string) $row->table_name][] = (string) $row->column_name;
        }

        $rarity = [];
        foreach ($columns as $table => $columnList) {
            if (array_intersect($columnList, ['rarity', 'bonus_rarity']) === []) {
                continue;
            }
            $rarity[$table] = $this->importService->rarityColumnsOf($table, $columnList);
        }

        return ['columns' => $columns, 'rarity' => $rarity];
    }

    /**
     * @param  array<string, array<int, string>>  $knownColumns
     * @return array<string, mixed>
     */
    private function readSheets(array $knownColumns): array
    {
        try {
            $service = ($this->sheetServiceFactory)();
            $configured = $service->isConfigured();
        } catch (Throwable $e) {
            $configured = false;
            $service = null;
            Log::warning('Google スプレッドシートの設定が不正', ['exception' => $e]);
        }
        if ($service === null || ! $configured) {
            throw new MasterDeployRunException(
                MasterDeployRunException::SHEET_NOT_CONFIGURED,
                'Google スプレッドシートのディレクトリ・認証情報が設定されていません（TOL_GOOGLE_SPREADSHEET_DIR と TOL_GOOGLE_SERVICE_ACCOUNT_JSON(_CONTENT)）。',
                422,
            );
        }

        try {
            return $service->readAllMasterTabs($knownColumns);
        } catch (Throwable $e) {
            Log::error('Google スプレッドシートの読み込みに失敗', ['exception' => $e]);
            throw new MasterDeployRunException(
                MasterDeployRunException::SHEET_READ_FAILED,
                'Google スプレッドシートの読み込みに失敗しました（再試行後）。しばらくしてからもう一度実行してください。',
                502,
                previous: $e,
            );
        }
    }

    /**
     * row_digest 用: deploy_key 列を持たない表のために、採用行の id => 元の deploy_key を渡す
     *
     * @param  array<string, array{adopted: array<int, array<string, mixed>>}>  $folded
     * @return array<string, array<string, string>>
     */
    private function buildDeployKeyLookup(array $folded): array
    {
        $lookup = [];
        foreach ($folded as $table => $fold) {
            if (str_ends_with($table, '__l10n')) {
                continue;
            }
            foreach ($fold['adopted'] as $entry) {
                $lookup[$table][(string) $entry['id']] = (string) ($entry['deploy_key'] ?? '');
            }
        }

        return $lookup;
    }

    private function loadFailed(Throwable $e): MasterDeployRunException
    {
        Log::error('マスターの DB への投入に失敗', ['exception' => $e]);

        return new MasterDeployRunException(
            MasterDeployRunException::LOAD_FAILED,
            'DB への投入に失敗しました: '.MasterVersionDatabase::safeMessage($e),
            500,
            previous: $e,
        );
    }
}
