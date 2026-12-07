<?php

namespace Tests\Unit\Domain\Version\Responses;

use App\Domain\Version\Responses\CheckResponse;
use App\Models\System\SysDeploy;
use App\Models\System\SysDeployAsset;
use App\Models\System\SysDeployMaster;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * asset.base_url は asset が出るとき（deployAsset がある）に限って載る
 */
class CheckResponseAssetBaseUrlTest extends TestCase
{
    private function makeDeploy(bool $withAsset): SysDeploy
    {
        $master = new SysDeployMaster(['hash' => 'master-hash']);
        $master->setRelation('tables', collect());

        $sysDeploy = new SysDeploy(['sys_deploy_master_id' => 7, 'sys_deploy_asset_id' => 3]);
        $sysDeploy->setRelation('deployMaster', $master);
        $sysDeploy->setRelation('deployAsset', $withAsset ? new SysDeployAsset(['hash' => 'asset-hash']) : null);

        return $sysDeploy;
    }

    #[Test]
    public function assetが出るときだけbase_urlが載る(): void
    {
        $data = (new CheckResponse(true, $this->makeDeploy(true), assetBaseUrl: 'https://assets.example.com'))->toArray();

        $this->assertSame('https://assets.example.com', $data['asset']['base_url']);
    }

    #[Test]
    public function assetが出ないときはbase_urlも出ない(): void
    {
        $data = (new CheckResponse(true, $this->makeDeploy(false), assetBaseUrl: 'https://assets.example.com'))->toArray();

        $this->assertArrayNotHasKey('asset', $data);
        $this->assertStringNotContainsString('base_url', json_encode($data, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function 更新が要らないときはasset自体が出ずbase_urlも出ない(): void
    {
        $data = (new CheckResponse(false, $this->makeDeploy(true), assetBaseUrl: 'https://assets.example.com'))->toArray();

        $this->assertArrayNotHasKey('asset', $data);
        $this->assertStringNotContainsString('base_url', json_encode($data, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function 値が無ければキー自体が無い(): void
    {
        $data = (new CheckResponse(true, $this->makeDeploy(true)))->toArray();

        $this->assertArrayNotHasKey('base_url', $data['asset']);
    }
}
