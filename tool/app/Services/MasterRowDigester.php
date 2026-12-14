<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Closure;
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
 * - シートを読んで検証・畳みする部分と `loadFailed`・`buildDeployKeyLookup` は `MasterSheetReader` にあり、build の `MasterBuildRunner` と共有する
 *   （build が manifest に書く `row_digest_list` と、追従検出の digest が食い違わないようにするため）
 */
class MasterRowDigester
{
    private readonly MasterSheetReader $sheetReader;

    private readonly MasterVersionDatabase $databases;

    private readonly MasterArtifactBuilder $builder;

    /**
     * @param  Closure(): GoogleSpreadsheetService|null  $sheetServiceFactory  `$sheetReader` を渡さないときだけ使う（Google の認証情報が無いとコンストラクタが例外を投げるので、使うときに作る）
     * @param  MasterSheetReader|null  $sheetReader  省略すると `$sheetServiceFactory`・`$validator`・`$importService` から作る
     */
    public function __construct(
        ?MasterDeployKeyPolicy $policy = null,
        ?Closure $sheetServiceFactory = null,
        ?MasterSheetValidator $validator = null,
        ?MasterImportService $importService = null,
        ?MasterVersionDatabase $databases = null,
        ?MasterArtifactBuilder $builder = null,
        ?MasterSheetReader $sheetReader = null,
    ) {
        $policy ??= MasterDeployKeyPolicy::fromConfig();
        $importService ??= new MasterImportService;
        $this->sheetReader = $sheetReader ?? new MasterSheetReader($validator ?? new MasterSheetValidator($policy), $importService, $sheetServiceFactory);
        $this->databases = $databases ?? new MasterVersionDatabase($importService);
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
        $prepared = $this->sheetReader->prepare($deployKey, false);
        $work = $this->databases->naming->workName();
        $localDir = sys_get_temp_dir().'/nexus-digest-'.bin2hex(random_bytes(6));
        try {
            $this->databases->createFromBase($work);
            try {
                $this->databases->rows->loadFolded($this->databases->connection(), $work, $prepared['folded']);
            } catch (Throwable $e) {
                throw $this->sheetReader->loadFailed($e);
            }
            try {
                $built = $this->builder->build($work, $deployKey, $localDir, $this->sheetReader->buildDeployKeyLookup($prepared['folded']), [
                    'built_env' => (string) config('app.env'),
                    'built_at' => now()->utc()->format('Y-m-d H:i:s'),
                    'source_kind' => 'build',
                ]);
            } catch (JsonException $e) {
                throw $this->sheetReader->loadFailed($e);
            } catch (Throwable $e) {
                Log::error('追従検出の成果物の書き出しに失敗', ['exception' => $e]);
                throw new MasterDeployRunException(MasterDeployRunException::EXPORT_FAILED, '追従検出の書き出しに失敗しました: '.MasterErrorMessage::safeMessage($e), 500, previous: $e);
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
}
