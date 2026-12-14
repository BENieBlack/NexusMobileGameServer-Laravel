<?php

namespace Tests\Unit\Repositories\Master;

use App\Models\Master\MstItem;
use App\Repositories\Master\MstItemRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * マスターキャッシュのスタンピード対策（キャッシュミス時のロック）を確かめる
 */
class MstRepositoryStampedeTest extends TestCase
{
    use RefreshMultipleDatabases;

    protected function setUp(): void
    {
        parent::setUp();

        CountingMstItem::$loadCount = 0;
        CountingMstItem::$failOnLoad = false;
        Cache::store('array')->flush();
    }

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

    private function countingRepository(): MstItemRepository
    {
        return new class extends MstItemRepository
        {
            protected string $modelClass = CountingMstItem::class;
        };
    }

    /**
     * ストアのモックを差し込む。get / lock / put は各テストで足す
     */
    private function missStore(): MockInterface
    {
        $store = Mockery::mock();
        Cache::shouldReceive('store')->with('redis')->andReturn($store);

        return $store;
    }

    public function test_ロックを取れたときはdbを1回だけ読んでロックを手放す(): void
    {
        $this->createItem();

        $lock = Mockery::mock();
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once();

        $store = $this->missStore();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        // 最初の get と、ロック取得後の再確認の get
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->once();
        Log::shouldReceive('warning')->never();

        $result = $this->countingRepository()->selectById('item_001');

        $this->assertNotNull($result);
        $this->assertSame(1, CountingMstItem::$loadCount);
    }

    public function test_ロックを待つ間に他のリクエストが保存していればdbを読まない(): void
    {
        $this->createItem();
        $cachedItem = MstItem::query()->where('id', 'item_001')->firstOrFail();

        $lock = Mockery::mock();
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once();

        $store = $this->missStore();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        // 最初の get はミス、ロック取得後の再確認の get で他のリクエストの保存分が見つかる
        $store->shouldReceive('get')->twice()->andReturn(null, ['item_001' => $cachedItem]);
        $store->shouldReceive('put')->never();

        $result = $this->countingRepository()->selectById('item_001');

        $this->assertNotNull($result);
        $this->assertSame(0, CountingMstItem::$loadCount);
    }

    public function test_ロックを待ち切れなければdbから直接読む(): void
    {
        $this->createItem();

        $lock = Mockery::mock();
        $lock->shouldReceive('get')->andReturn(false);
        $lock->shouldReceive('release')->never();

        $store = $this->missStore();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->once();

        $start = microtime(true);
        $result = $this->countingRepository()->selectById('item_001');
        $elapsed = microtime(true) - $start;

        $this->assertNotNull($result);
        $this->assertSame(1, CountingMstItem::$loadCount);
        // 待つのは数百 ms まで
        $this->assertLessThan(2.0, $elapsed);
    }

    public function test_ロックの取得で例外になってもdbから直接読む(): void
    {
        $this->createItem();

        $store = $this->missStore();
        $store->shouldReceive('lock')->andThrow(new RuntimeException('Connection refused'));
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->andThrow(new RuntimeException('Connection refused'));
        Log::shouldReceive('warning')->never();

        $result = $this->countingRepository()->selectById('item_001');

        $this->assertNotNull($result);
        $this->assertSame(1, CountingMstItem::$loadCount);
    }

    public function test_ロックの解放で例外になっても結果を返す(): void
    {
        $this->createItem();

        $lock = Mockery::mock();
        $lock->shouldReceive('get')->andReturn(true);
        $lock->shouldReceive('release')->andThrow(new RuntimeException('Connection lost'));

        $store = $this->missStore();
        $store->shouldReceive('lock')->andReturn($lock);
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->andReturn(true);

        $result = $this->countingRepository()->selectById('item_001');

        $this->assertNotNull($result);
    }

    public function test_保存はロックを手放すより先に行う(): void
    {
        $this->createItem();

        $lock = Mockery::mock();
        $store = $this->missStore();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        $store->shouldReceive('get')->once()->andReturn(null)->ordered();
        $lock->shouldReceive('get')->once()->andReturn(true)->ordered();
        $store->shouldReceive('get')->once()->andReturn(null)->ordered();
        $store->shouldReceive('put')->once()->ordered();
        $lock->shouldReceive('release')->once()->ordered();

        $this->assertNotNull($this->countingRepository()->selectById('item_001'));
    }

    public function test_保存だけ失敗してもロックを手放し結果を返す(): void
    {
        $this->createItem();

        $lock = Mockery::mock();
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once();

        $store = $this->missStore();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->once()->andThrow(new RuntimeException('Connection lost on put'));
        Log::shouldReceive('warning')->never();

        $this->assertNotNull($this->countingRepository()->selectById('item_001'));
        $this->assertSame(1, CountingMstItem::$loadCount);
    }

    public function test_storeの取得で例外になってもdbから直接読む(): void
    {
        $this->createItem();

        Cache::shouldReceive('store')->with('redis')->andThrow(new RuntimeException('Connection refused'));
        Log::shouldReceive('warning')->once();

        $this->assertNotNull($this->countingRepository()->selectById('item_001'));
        $this->assertSame(1, CountingMstItem::$loadCount);
    }

    public function test_実ストアでは保存済みなので2回目はdbを読まない(): void
    {
        $this->createItem();

        $this->assertNotNull($this->arrayStoreRepository()->selectById('item_001'));
        $this->assertNotNull($this->arrayStoreRepository()->selectById('item_001'));

        $this->assertSame(1, CountingMstItem::$loadCount);
        $this->assertTrue($this->lockIsFree(), 'ロックが手放されていない');
    }

    public function test_読み込み自身の例外はロックを手放して伝わる(): void
    {
        $this->createItem();
        CountingMstItem::$failOnLoad = true;

        try {
            $this->arrayStoreRepository()->selectById('item_001');
            $this->fail('例外が伝わるはず');
        } catch (RuntimeException $e) {
            $this->assertSame('DB down', $e->getMessage());
        }

        $this->assertTrue($this->lockIsFree(), 'ロックが手放されていない');
        $this->assertSame(1, CountingMstItem::$loadCount, 'DB 直読みでやり直してはいけない');
    }

    private function arrayStoreRepository(): MstItemRepository
    {
        return new class extends MstItemRepository
        {
            protected string $modelClass = CountingMstItem::class;

            protected string $cacheDriver = 'array';
        };
    }

    private function lockIsFree(): bool
    {
        $dbName = DB::connection('master')->getDatabaseName();
        $table = (new MstItem)->getTable();
        $lock = Cache::store('array')->lock("lock:mst:{$dbName}:{$table}:all", 10);

        return $lock->get();
    }
}

class CountingMstItem extends MstItem
{
    public static int $loadCount = 0;

    public static bool $failOnLoad = false;

    public static function all($columns = ['*'])
    {
        self::$loadCount++;

        if (self::$failOnLoad) {
            throw new RuntimeException('DB down');
        }

        return parent::all($columns);
    }
}
