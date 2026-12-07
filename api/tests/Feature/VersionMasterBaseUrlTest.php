<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\RefreshMultipleDatabases;
use Tests\Support\SysDeployMasterColumns;
use Tests\TestCase;

/**
 * GET・POST /auth/version の master.base_url（ADR 0008）。
 * 設定があり検査を通るときだけ載せ、未設定・不正ならキー自体を返さない。url は相対パスのまま
 */
class VersionMasterBaseUrlTest extends TestCase
{
    use RefreshMultipleDatabases;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearDeployData();
        $this->seedDeploy();
    }

    protected function tearDown(): void
    {
        $this->clearDeployData();

        parent::tearDown();
    }

    private function clearDeployData(): void
    {
        foreach (['sys_deploy', 'sys_deploy_master_table', 'sys_deploy_master', 'sys_deploy_asset'] as $table) {
            DB::connection('system')->table($table)->delete();
        }
    }

    private function seedDeploy(): void
    {
        $masterId = DB::connection('system')->table('sys_deploy_master')->insertGetId([
            'deploy_key' => 2026010101,
            'hash' => hash('sha256', 'master'),
            ...SysDeployMasterColumns::for(2026010101, 'master', (string) config('database.connections.master.database')),
            'deploy_date' => '2026-01-01',
            'deploy_count' => 1,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $assetId = DB::connection('system')->table('sys_deploy_asset')->insertGetId([
            'deploy_key' => 2026010101,
            'hash' => hash('sha256', 'asset'),
            'deploy_date' => '2026-01-01',
            'deploy_count' => 1,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('system')->table('sys_deploy')->insert([
            'deploy_key' => 2026010101,
            'start_at' => now()->subMinute(),
            'sys_deploy_master_id' => $masterId,
            'sys_deploy_asset_id' => $assetId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('system')->table('sys_deploy_master_table')->insert([
            'sys_deploy_master_id' => $masterId,
            'table_name' => 'mst_item',
            'hash' => 'hash-mst_item',
            'file_size' => 1000,
            'file_name' => 'mst_item.sqlite',
            'public_url' => '/masterdata/2026010101_abc/mst_item.sqlite',
        ]);
    }

    public function test_設定があればmasterにbase_urlが載りurlは相対パスのまま(): void
    {
        config(['master_distribution.base_url' => 'https://cdn.example.com', 'app.env' => 'production']);

        $response = $this->getJson('/api/auth/version');

        $response->assertOk();
        $this->assertSame('https://cdn.example.com', $response->json('master.base_url'));
        $this->assertSame('/masterdata/2026010101_abc/mst_item.sqlite', $response->json('master.tables.mst_item.url'));
    }

    public function test_getとpostは同じ応答(): void
    {
        config(['master_distribution.base_url' => 'https://cdn.example.com', 'app.env' => 'production']);

        ['token' => $token] = $this->signUpPlayer();
        $headers = $this->authHeaders($token) + ['X-Platform' => 'Apple'];

        $get = $this->getJson('/api/auth/version');
        $post = $this->postJson('/api/auth/version', [], $headers);

        $get->assertOk();
        $post->assertOk();
        $this->assertSame('https://cdn.example.com', $post->json('master.base_url'));
        $this->assertSame($get->json(), $post->json());
    }

    public function test_未設定と空文字ではキー自体を返さず警告も出さない(): void
    {
        ['token' => $token] = $this->signUpPlayer();
        $headers = $this->authHeaders($token) + ['X-Platform' => 'Apple'];
        Log::spy();

        foreach ([null, ''] as $value) {
            config(['master_distribution.base_url' => $value]);

            foreach ([$this->getJson('/api/auth/version'), $this->postJson('/api/auth/version', [], $headers)] as $response) {
                $response->assertOk();
                $this->assertArrayNotHasKey('base_url', $response->json('master'));
                $this->assertSame(['sys_deploy_master_id', 'hash', 'tables'], array_keys($response->json('master')));
            }
        }

        Log::shouldNotHaveReceived('warning');
    }

    public function test_不正な値はキー自体を返さず応答は壊れず警告を1回出す(): void
    {
        $cases = [
            ['https://cdn.example.com/masterdata', 'production'],
            ['https://cdn.example.com/', 'production'],
            ['http://cdn.example.com', 'production'],
        ];

        Log::spy();

        foreach ($cases as [$value, $env]) {
            config(['master_distribution.base_url' => $value, 'app.env' => $env]);

            $response = $this->getJson('/api/auth/version');

            $response->assertOk();
            $this->assertTrue($response->json('needs_update'));
            $this->assertArrayNotHasKey('base_url', $response->json('master'));
            $this->assertCount(1, $response->json('master.tables'));
        }

        // 1 リクエストにつき 1 回
        Log::shouldHaveReceived('warning')->times(count($cases));
    }

    public function test_設定があればassetにbase_urlが載りmasterとは独立している(): void
    {
        config(['master_distribution.base_url' => null, 'master_distribution.asset_base_url' => 'https://assets.example.com', 'app.env' => 'production']);

        $response = $this->getJson('/api/auth/version');

        $response->assertOk();
        $this->assertSame('https://assets.example.com', $response->json('asset.base_url'));
        $this->assertSame(['sys_deploy_asset_id', 'hash', 'base_url'], array_keys($response->json('asset')));
        $this->assertArrayNotHasKey('base_url', $response->json('master'));

        config(['master_distribution.base_url' => 'https://cdn.example.com', 'master_distribution.asset_base_url' => null]);

        $response = $this->getJson('/api/auth/version');

        $this->assertSame('https://cdn.example.com', $response->json('master.base_url'));
        $this->assertSame(['sys_deploy_asset_id', 'hash'], array_keys($response->json('asset')));
    }

    public function test_asset_base_urlのgetとpostは同じ応答(): void
    {
        config(['master_distribution.asset_base_url' => 'https://assets.example.com', 'app.env' => 'production']);

        ['token' => $token] = $this->signUpPlayer();
        $headers = $this->authHeaders($token) + ['X-Platform' => 'Apple'];

        $get = $this->getJson('/api/auth/version');
        $post = $this->postJson('/api/auth/version', [], $headers);

        $this->assertSame('https://assets.example.com', $post->json('asset.base_url'));
        $this->assertSame($get->json(), $post->json());
    }

    public function test_asset_base_urlの未設定と空文字ではキー自体を返さず警告も出さない(): void
    {
        Log::spy();

        foreach ([null, ''] as $value) {
            config(['master_distribution.asset_base_url' => $value]);

            $response = $this->getJson('/api/auth/version');

            $response->assertOk();
            $this->assertArrayNotHasKey('base_url', $response->json('asset'));
        }

        Log::shouldNotHaveReceived('warning');
    }

    public function test_asset_base_urlが不正ならキーを返さず警告にasset側の名前が入る(): void
    {
        config(['master_distribution.asset_base_url' => 'https://assets.example.com/asset/', 'app.env' => 'production']);

        Log::shouldReceive('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains($message, 'ASSET_PUBLIC_BASE_URL')
                && str_contains($message, 'asset.base_url')
                && ! in_array('https://assets.example.com/asset/', $context, true)
        );

        $response = $this->getJson('/api/auth/version');

        $response->assertOk();
        $this->assertArrayNotHasKey('base_url', $response->json('asset'));
        $this->assertSame(['sys_deploy_asset_id', 'hash'], array_keys($response->json('asset')));
    }
}
