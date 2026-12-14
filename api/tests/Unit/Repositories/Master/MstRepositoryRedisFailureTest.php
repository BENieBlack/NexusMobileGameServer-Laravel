<?php

namespace Tests\Unit\Repositories\Master;

use App\Models\Master\MstItem;
use App\Repositories\Master\MstItemRepository;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * Redis 障害時にマスターキャッシュが DB へ切り替わることを確かめる
 */
class MstRepositoryRedisFailureTest extends TestCase
{
    use RefreshMultipleDatabases;

    private function createItem(): void
    {
        MstItem::create([
            'id' => 'item_001',
            'deploy_key' => 2026010101,
            'type' => 'consumable',
            'effect' => 'heal_hp',
            'value' => 50.0,
        ]);
    }

    public function test_redisが落ちていてもdbから読める(): void
    {
        $this->createItem();

        $store = Mockery::mock();
        $store->shouldReceive('get')->once()->andThrow(new RuntimeException('Connection refused'));
        Cache::shouldReceive('store')->with('redis')->andReturn($store);
        Log::shouldReceive('warning')->once();

        $result = (new MstItemRepository)->selectById('item_001');

        $this->assertNotNull($result);
        $this->assertSame('consumable', $result->type);
    }

    public function test_読み込み後の保存だけ失敗しても二重に読まず結果を返す(): void
    {
        $this->createItem();

        $store = Mockery::mock();
        $store->shouldReceive('remember')->andReturnUsing(function ($key, $ttl, Closure $callback) {
            $callback();

            throw new RuntimeException('Connection lost on put');
        });
        Cache::shouldReceive('store')->with('redis')->andReturn($store);
        Log::shouldReceive('warning')->once();

        $result = (new MstItemRepository)->selectById('item_001');

        $this->assertNotNull($result);
    }

    public function test_db側の例外は握りつぶさない(): void
    {
        $lock = Mockery::mock();
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once();

        $store = Mockery::mock();
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('lock')->once()->andReturn($lock);
        $store->shouldReceive('put')->never();
        Cache::shouldReceive('store')->with('redis')->andReturn($store);
        Log::shouldReceive('warning')->never();

        $repository = new class extends MstItemRepository
        {
            protected string $modelClass = BrokenMstItem::class;
        };

        $this->expectException(RuntimeException::class);
        $repository->selectById('item_001');
    }
}

class BrokenMstItem extends MstItem
{
    public static function all($columns = ['*'])
    {
        throw new RuntimeException('DB down');
    }
}
