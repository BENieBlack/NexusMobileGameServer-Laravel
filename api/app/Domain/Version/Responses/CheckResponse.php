<?php

namespace App\Domain\Version\Responses;

use App\Domain\_BaseResponse;
use App\Models\System\SysDeploy;
use App\Models\System\SysMaintenance;

class CheckResponse extends _BaseResponse
{
    /**
     * @param  bool  $needsUpdate  マスターデータまたはアセットの更新が必要か
     * @param  SysDeploy|null  $sysDeploy  最新のデプロイ情報（リレーション込み）
     * @param  SysMaintenance|null  $sysMaintenance  メンテナンス情報
     * @param  string|null  $masterBaseUrl  マスター配信の基準 URL（検査済み。null なら master.base_url を返さない）
     * @param  string|null  $assetBaseUrl  アセット配信の基準 URL（検査済み。null なら asset.base_url を返さない。asset が出ないときも出さない）
     */
    public function __construct(
        public readonly bool $needsUpdate,
        public readonly ?SysDeploy $sysDeploy = null,
        public readonly ?SysMaintenance $sysMaintenance = null,
        public readonly ?string $masterBaseUrl = null,
        public readonly ?string $assetBaseUrl = null,
    ) {}

    /**
     * 配列に変換
     */
    public function toArray(): array
    {
        $data = [
            'needs_update' => $this->needsUpdate,
        ];

        // メンテナンス情報は常に含める
        if ($this->sysMaintenance !== null) {
            $data['maintenance'] = $this->sysMaintenance->toArray();
        }

        if ($this->needsUpdate && $this->sysDeploy !== null) {
            $data['sys_deploy_id'] = $this->sysDeploy->getKey();
            $data['latest_deploy_key'] = $this->sysDeploy->getDeployKey();

            // マスターデータ情報
            if ($this->sysDeploy->deployMaster !== null) {
                // キーはマスターのテーブル名（table_name 列）。getTableName() は DB テーブル名で全行同じ値になる
                $tableArray = [];
                foreach ($this->sysDeploy->deployMaster->tables as $table) {
                    $tableArray[$table->getMasterTableName()] = [
                        'hash' => $table->getHash(),
                        'url' => $table->getPublicUrl(),
                        'file_size' => $table->getFileSize(),
                    ];
                }
                $data['master'] = [
                    'sys_deploy_master_id' => $this->sysDeploy->getSysDeployMasterId(),
                    'hash' => $this->sysDeploy->deployMaster->getHash(),
                    // 0 件のときは JSON の `[]`（配列）ではなく `{}`（テーブル名キーの辞書）で返す
                    'tables' => $tableArray === [] ? (object) [] : $tableArray,
                ];
                // 加算的な項目。未設定・不正なら キー自体を返さない（null は返さない）。url・public_url は相対パスのまま
                if ($this->masterBaseUrl !== null) {
                    $data['master']['base_url'] = $this->masterBaseUrl;
                }
            }

            // アセットデータ情報
            if ($this->sysDeploy->deployAsset !== null) {
                $data['asset'] = [
                    'sys_deploy_asset_id' => $this->sysDeploy->getSysDeployAssetId(),
                    'hash' => $this->sysDeploy->deployAsset->getHash(),
                ];
                // 加算的な予約の項目（クライアントは今は使わない）。未設定・不正ならキー自体を返さない
                if ($this->assetBaseUrl !== null) {
                    $data['asset']['base_url'] = $this->assetBaseUrl;
                }
            }
        }

        return $data;
    }
}
