<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 成果物を自環境のストレージに置く（build・import の store 段階。状態を持たない）
 *
 * 同じ `{deploy_key}_{hash16}` に完成した成果物（manifest.json）があれば、hash を比べて同じなら作り直さず既存を使い
 * （配信 SQLite のバイトが違っても既存が正。db.md 6.5.2）、違えば artifact_dir_collision で止める。置けなければ store_failed
 */
class MasterArtifactPlacer
{
    private readonly MasterArtifactStore $store;

    public function __construct(?MasterArtifactStore $store = null)
    {
        $this->store = $store ?? new MasterArtifactStore;
    }

    /**
     * @param  array<string, array{hash: string, file_name: string, file_size: int, public_url: string}>  $tables  新しく置くときに返す表の一覧
     * @return array{reused: bool, tables: array<string, array{hash: string, file_name: string, file_size: int, public_url: string}>}
     *
     * @throws MasterDeployRunException
     */
    public function place(string $artifactDir, string $hash, array $tables, string $localDir): array
    {
        try {
            $existing = $this->store->manifest($artifactDir);
            if ($existing === null) {
                $this->store->put($localDir, $artifactDir);

                return ['reused' => false, 'tables' => $tables];
            }
        } catch (Throwable $e) {
            Log::error('マスターの成果物の配置に失敗', ['exception' => $e]);
            throw new MasterDeployRunException(
                MasterDeployRunException::STORE_FAILED,
                '成果物のストレージへの配置に失敗しました: '.MasterErrorMessage::safeMessage($e),
                500,
                previous: $e,
            );
        }

        if (($existing['hash'] ?? null) !== $hash) {
            throw new MasterDeployRunException(
                MasterDeployRunException::ARTIFACT_DIR_COLLISION,
                "同じ名前の成果物ディレクトリが既にあり、完全な hash が違います（先頭 16 文字だけが同じ）: {$artifactDir}",
                500,
            );
        }

        return ['reused' => true, 'tables' => $this->tableMap($existing, $artifactDir)];
    }

    /**
     * manifest の group_list から、表（グループ）ごとの配信ファイルの一覧を作る（`MasterArtifactBuilder` の `tables` と同じ形）
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, array{hash: string, file_name: string, file_size: int, public_url: string}>
     */
    public function tableMap(array $manifest, string $artifactDir): array
    {
        $tables = [];
        foreach ((array) ($manifest['group_list'] ?? []) as $group) {
            $tables[(string) $group['group']] = [
                'hash' => (string) $group['sqlite_sha256'],
                'file_name' => (string) $group['file_name'],
                'file_size' => (int) $group['file_size'],
                'public_url' => '/masterdata/'.$artifactDir.'/'.$group['file_name'],
            ];
        }

        return $tables;
    }
}
