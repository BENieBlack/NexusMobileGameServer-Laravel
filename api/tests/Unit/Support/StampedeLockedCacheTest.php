<?php

namespace Tests\Unit\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use Nexus\Core\Support\StampedeLockedCache;
use RuntimeException;
use Tests\TestCase;

/**
 * キャッシュミス時のロック（スタンピード対策）の共通部品を確かめる（MstRepositoryStampedeTest と同じ観点）
 */
class StampedeLockedCacheTest extends TestCase
{
    private int $loadCount = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadCount = 0;
        Cache::store('array')->flush();
    }

    private function loader(): Closure
    {
        return function (): array {
            $this->loadCount++;

            return ['loaded'];
        };
    }

    private function nullLoader(): Closure
    {
        return function (): mixed {
            $this->loadCount++;

            return null;
        };
    }

    private function store(): MockInterface
    {
        $store = Mockery::mock();
        Cache::shouldReceive('store')->with('redis')->andReturn($store);

        return $store;
    }

    /**
     * 取れるロックを返す。release の回数も固定する
     */
    private function lock(int $releaseTimes = 1): MockInterface
    {
        $lock = Mockery::mock();
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->times($releaseTimes);

        return $lock;
    }

    public function test_ロックを取れたときは読み込みを1回だけしてロックを手放す(): void
    {
        $store = $this->store();
        $store->shouldReceive('lock')->once()->with('lock:k', 10)->andReturn($this->lock());
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->once()->with('k', ['loaded'], 60);

        $this->assertSame(['loaded'], StampedeLockedCache::remember('redis', 'k', 60, $this->loader()));
        $this->assertSame(1, $this->loadCount);
    }

    public function test_ヒット時はロックもローダも使わず保存し直さない(): void
    {
        $store = $this->store();
        $store->shouldReceive('get')->twice()->with('k')->andReturn(['cached']);
        $store->shouldReceive('lock')->never();
        $store->shouldReceive('put')->never();

        foreach ([false, true] as $degrade) {
            $this->assertSame(['cached'], StampedeLockedCache::remember('redis', 'k', 60, $this->loader(), $degrade));
        }

        $this->assertSame(0, $this->loadCount);
    }

    public function test_ロックを待つ間に保存されていれば読み込まず保存し直さない(): void
    {
        $store = $this->store();
        $store->shouldReceive('lock')->once()->andReturn($this->lock());
        $store->shouldReceive('get')->twice()->andReturn(null, ['cached']);
        $store->shouldReceive('put')->never();

        $this->assertSame(['cached'], StampedeLockedCache::remember('redis', 'k', 60, $this->loader()));
        $this->assertSame(0, $this->loadCount);
    }

    public function test_ロックを待ち切れなければ直接読む(): void
    {
        $lock = Mockery::mock();
        $lock->shouldReceive('get')->andReturn(false);
        $lock->shouldReceive('release')->never();

        $store = $this->store();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->once();

        $start = microtime(true);
        $result = StampedeLockedCache::remember('redis', 'k', 60, $this->loader());

        $this->assertSame(['loaded'], $result);
        $this->assertSame(1, $this->loadCount);
        $this->assertLessThan(2.0, microtime(true) - $start);
    }

    public function test_ロックの取得で例外になっても直接読む(): void
    {
        $store = $this->store();
        $store->shouldReceive('lock')->andThrow(new RuntimeException('Connection refused'));
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->andReturn(true);

        $this->assertSame(['loaded'], StampedeLockedCache::remember('redis', 'k', 60, $this->loader()));
        $this->assertSame(1, $this->loadCount);
    }

    public function test_ロックの解放で例外になっても結果を返す(): void
    {
        $lock = Mockery::mock();
        $lock->shouldReceive('get')->andReturn(true);
        $lock->shouldReceive('release')->andThrow(new RuntimeException('Connection lost'));

        $store = $this->store();
        $store->shouldReceive('lock')->andReturn($lock);
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->andReturn(true);

        $this->assertSame(['loaded'], StampedeLockedCache::remember('redis', 'k', 60, $this->loader()));
    }

    public function test_保存はロックを手放すより先に行う(): void
    {
        $lock = Mockery::mock();
        $lock->shouldReceive('get')->once()->andReturn(true)->ordered();

        $store = $this->store();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        $store->shouldReceive('get')->twice()->andReturn(null)->ordered();
        $store->shouldReceive('put')->once()->ordered();
        $lock->shouldReceive('release')->once()->ordered();

        StampedeLockedCache::remember('redis', 'k', 60, $this->loader());
    }

    public function test_縮退モードでは保存だけ失敗してもロックを手放し結果を返す(): void
    {
        $store = $this->store();
        $store->shouldReceive('lock')->once()->andReturn($this->lock());
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->once()->andThrow(new RuntimeException('Connection lost on put'));
        Log::shouldReceive('warning')->never();

        $this->assertSame(['loaded'], StampedeLockedCache::remember('redis', 'k', 60, $this->loader(), true));
        $this->assertSame(1, $this->loadCount);
    }

    public function test_縮退モードでは再確認のgetが例外でも直接読む(): void
    {
        $store = $this->store();
        $store->shouldReceive('lock')->once()->andReturn($this->lock());
        $calls = 0;
        $store->shouldReceive('get')->twice()->andReturnUsing(function () use (&$calls) {
            if ($calls++ === 0) {
                return null;
            }

            throw new RuntimeException('Connection lost on get');
        });
        $store->shouldReceive('put')->once();
        Log::shouldReceive('warning')->never();

        $this->assertSame(['loaded'], StampedeLockedCache::remember('redis', 'k', 60, $this->loader(), true));
        $this->assertSame(1, $this->loadCount);
    }

    public function test_縮退モードではロック取得が例外でも直接読む(): void
    {
        $store = $this->store();
        $store->shouldReceive('lock')->andThrow(new RuntimeException('Connection refused'));
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->once();
        Log::shouldReceive('warning')->never();

        $this->assertSame(['loaded'], StampedeLockedCache::remember('redis', 'k', 60, $this->loader(), true));
        $this->assertSame(1, $this->loadCount);
    }

    public function test_縮退モードではstoreの取得で例外になっても直接読む(): void
    {
        Cache::shouldReceive('store')->with('redis')->andThrow(new RuntimeException('Connection refused'));
        Log::shouldReceive('warning')->once();

        $this->assertSame(['loaded'], StampedeLockedCache::remember('redis', 'k', 60, $this->loader(), true));
        $this->assertSame(1, $this->loadCount);
    }

    public function test_縮退しないモードではstoreの例外が従来どおり伝わる(): void
    {
        Cache::shouldReceive('store')->with('redis')->andThrow(new RuntimeException('Connection refused'));
        Log::shouldReceive('warning')->never();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Connection refused');

        try {
            StampedeLockedCache::remember('redis', 'k', 60, $this->loader());
        } finally {
            $this->assertSame(0, $this->loadCount);
        }
    }

    public function test_縮退しないモードでは再確認のgetの例外が伝わりロックを手放す(): void
    {
        $store = $this->store();
        $store->shouldReceive('lock')->once()->andReturn($this->lock());
        $calls = 0;
        $store->shouldReceive('get')->twice()->andReturnUsing(
            function () use (&$calls) {
                if ($calls++ === 0) {
                    return null;
                }

                throw new RuntimeException('Connection lost on get');
            }
        );
        $store->shouldReceive('put')->never();

        try {
            StampedeLockedCache::remember('redis', 'k', 60, $this->loader());
            $this->fail('例外が伝わるはず');
        } catch (RuntimeException $e) {
            $this->assertSame('Connection lost on get', $e->getMessage());
        }

        $this->assertSame(0, $this->loadCount);
    }

    public function test_縮退しないモードではputの例外が伝わりロックを手放す(): void
    {
        $store = $this->store();
        $store->shouldReceive('lock')->once()->andReturn($this->lock());
        $store->shouldReceive('get')->twice()->andReturn(null);
        $store->shouldReceive('put')->once()->andThrow(new RuntimeException('Connection lost on put'));

        try {
            StampedeLockedCache::remember('redis', 'k', 60, $this->loader());
            $this->fail('例外が伝わるはず');
        } catch (RuntimeException $e) {
            $this->assertSame('Connection lost on put', $e->getMessage());
        }
    }

    public function test_ローダがnullを返すと保存せずロックをすぐ手放す(): void
    {
        $lock = Mockery::mock();
        $lock->shouldReceive('get')->twice()->andReturn(true);
        $lock->shouldReceive('release')->twice();

        $store = $this->store();
        $store->shouldReceive('lock')->twice()->andReturn($lock);
        $store->shouldReceive('get')->times(4)->andReturn(null);
        $store->shouldReceive('put')->never();
        $store->shouldReceive('forget')->never();

        foreach ([false, true] as $degrade) {
            $this->assertNull(StampedeLockedCache::remember('redis', 'k', 60, $this->nullLoader(), $degrade));
        }

        $this->assertSame(2, $this->loadCount);
    }

    public function test_実ストアでnullは残らず2回目も読み込みロックは手放されている(): void
    {
        $this->assertNull(StampedeLockedCache::remember('array', 'k', 60, $this->nullLoader()));
        $this->assertTrue(Cache::store('array')->lock('lock:k', 10)->get(), 'ロックが手放されていない');
        Cache::store('array')->lock('lock:k')->forceRelease();

        $this->assertNull(StampedeLockedCache::remember('array', 'k', 60, $this->nullLoader()));
        $this->assertSame(2, $this->loadCount);
        $this->assertFalse(Cache::store('array')->has('k'));
    }

    public function test_実ストアでは保存済みなので2回目は読み込まない(): void
    {
        $this->assertSame(['loaded'], StampedeLockedCache::remember('array', 'k', 60, $this->loader()));
        $this->assertSame(['loaded'], StampedeLockedCache::remember('array', 'k', 60, $this->loader()));

        $this->assertSame(1, $this->loadCount);
        $this->assertTrue(Cache::store('array')->lock('lock:k', 10)->get(), 'ロックが手放されていない');
    }

    public function test_読み込み自身の例外はロックを手放して伝わる(): void
    {
        foreach ([false, true] as $degrade) {
            Cache::store('array')->flush();
            $count = 0;

            try {
                StampedeLockedCache::remember('array', 'k', 60, function () use (&$count) {
                    $count++;

                    throw new RuntimeException('DB down');
                }, $degrade);
                $this->fail('例外が伝わるはず');
            } catch (RuntimeException $e) {
                $this->assertSame('DB down', $e->getMessage());
            }

            $this->assertSame(1, $count, 'やり直してはいけない');
            $this->assertTrue(Cache::store('array')->lock('lock:k', 10)->get(), 'ロックが手放されていない');
            Cache::store('array')->lock('lock:k')->forceRelease();
        }
    }
}
