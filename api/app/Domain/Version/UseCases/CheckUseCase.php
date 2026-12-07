<?php

namespace App\Domain\Version\UseCases;

use App\Domain\_BaseUseCase;
use App\Domain\Version\Responses\CheckResponse;
use App\Domain\Version\Services\VersionService;
use App\Domain\Version\Support\PublicBaseUrl;

/**
 * CheckUseCase
 *
 * バージョンチェックのユースケース
 */
class CheckUseCase extends _BaseUseCase
{
    public function __construct(
        private readonly VersionService $versionService
    ) {}

    /**
     * バージョンチェックを実行
     *
     * @param  int|null  $deployVersion  デプロイバージョン
     */
    public function handle(?int $deployVersion): CheckResponse
    {
        // 読み取りだけなのでトランザクションを張らない（全接続の BEGIN/COMMIT を省く）
        return $this->executeReadOnly(function () use ($deployVersion) {
            // Serviceからデータを取得 [sysDeploy, sysMaintenance]
            [$sysDeploy, $sysMaintenance] = $this->versionService->checkVersion($deployVersion);

            // sysDeployがnullの場合は更新不要
            if ($sysDeploy === null) {
                return new CheckResponse(needsUpdate: false, sysMaintenance: $sysMaintenance);
            }

            return new CheckResponse(
                needsUpdate: true,
                sysDeploy: $sysDeploy,
                sysMaintenance: $sysMaintenance,
                masterBaseUrl: PublicBaseUrl::resolve(
                    config('master_distribution.base_url'),
                    (string) config('app.env'),
                    'master.base_url',
                    'MASTER_PUBLIC_BASE_URL',
                ),
                assetBaseUrl: PublicBaseUrl::resolve(
                    config('master_distribution.asset_base_url'),
                    (string) config('app.env'),
                    'asset.base_url',
                    'ASSET_PUBLIC_BASE_URL',
                ),
            );
        });
    }
}
