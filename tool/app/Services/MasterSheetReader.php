<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * シートとマスター定義（基底 DB の列・rarity 列の型）を読み、検証して畳む（実行記録・ロック・作業用 DB・ストレージ・sys には触れない）
 *
 * 設計: docs/design/master-distribution/db.md 6.6（build の read → validate → fold）・6.7（追従検出）
 *
 * - `MasterBuildRunner`（build）と `MasterRowDigester`（追従検出）が共有する。両者の読み方を 1 つにして、build が manifest に書く
 *   `row_digest_list` と追従検出の digest が食い違わないようにする
 * - 実行記録の phase 更新は呼び出し側（`MasterBuildRunner`）が `prepare` の `$onPhase` で行う
 */
class MasterSheetReader
{
    /** @var Closure(): GoogleSpreadsheetService */
    private readonly Closure $sheetServiceFactory;

    /**
     * @param  Closure(): GoogleSpreadsheetService|null  $sheetServiceFactory  Google の認証情報が無いとコンストラクタが例外を投げるので、使うときに作る
     */
    public function __construct(
        private readonly MasterSheetValidator $validator,
        private readonly MasterImportService $importService,
        ?Closure $sheetServiceFactory = null,
    ) {
        $this->sheetServiceFactory = $sheetServiceFactory ?? fn (): GoogleSpreadsheetService => new GoogleSpreadsheetService;
    }

    /**
     * 読む → 検証 → 畳む（版の DB も sys も変えない）
     *
     * @param  (Closure(string): void)|null  $onPhase  'read'・'validate'・'fold' の各段階の直前に呼ぶ（build が実行記録の phase を更新する）
     * @return array{
     *   assembled: array<string, mixed>,
     *   folded: array<string, array{adopted: array<int, array<string, mixed>>, adopted_index_list: array<int, int>, input_rows: int, replaced: bool}>,
     *   validation: array<string, mixed>,
     *   inventory: array<string, mixed>|null
     * }
     *
     * @throws MasterDeployRunException sheet_not_configured・sheet_read_failed・sheet_invalid
     */
    public function prepare(int $deployKey, bool $dryRun, ?Closure $onPhase = null): array
    {
        if ($onPhase !== null) {
            $onPhase('read');
        }
        $schema = $this->loadMstSchema();
        $assembled = $this->readSheets($schema['columns']);

        if ($onPhase !== null) {
            $onPhase('validate');
        }
        /** @var array{tables: array<string, array{entries: array<int, array<string, mixed>>, has_deploy_key_column: bool}>, error_list?: array<int, array{code: string, sheet: string, message: string}>} $assembled */
        $validation = $this->validator->validate($assembled, $deployKey, $schema['columns'], $schema['rarity'], $dryRun);
        $inventory = $dryRun ? MasterDeployInventory::build($assembled['tables'], (int) config('master_deploy.reserved_floor')) : null;
        if ($validation['error_total'] > 0) {
            $extra = ['error_total' => $validation['error_total'], 'error_count_by_code' => $validation['error_count_by_code']];
            if ($inventory !== null) {
                $extra['inventory'] = $inventory;
            }

            throw new MasterDeployRunException(
                MasterDeployRunException::SHEET_INVALID,
                "シートの検証で {$validation['error_total']} 件の問題が見つかりました（先頭 ".count($validation['error_list']).' 件を表示）。',
                422,
                $validation['error_list'],
                null,
                $extra,
            );
        }

        if ($onPhase !== null) {
            $onPhase('fold');
        }

        return [
            'assembled' => $assembled,
            'folded' => MasterOverlayFolder::fold($assembled['tables'], $deployKey),
            'validation' => $validation,
            'inventory' => $inventory,
        ];
    }

    /**
     * mst の表ごとの列名と rarity 列の型（検証 V02・V09・V10 用。基底 DB から読む）
     *
     * @return array{columns: array<string, array<int, string>>, rarity: array<string, array<string, array{kind: 'enum', values: array<int, string>, nullable: bool}|array{kind: 'int', nullable: bool}>>}
     */
    public function loadMstSchema(): array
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
     *
     * @throws MasterDeployRunException sheet_not_configured・sheet_read_failed
     */
    public function readSheets(array $knownColumns): array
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
    public function buildDeployKeyLookup(array $folded): array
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

    /** 作業用 DB・版の DB への投入（や成果物のハッシュ化）の失敗を load_failed にする */
    public function loadFailed(Throwable $e): MasterDeployRunException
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
