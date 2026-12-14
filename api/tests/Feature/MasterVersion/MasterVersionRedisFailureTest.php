<?php

namespace Tests\Feature\MasterVersion;

use App\Repositories\System\SysDeployRepository;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\RefreshMultipleDatabases;
use Tests\Support\SysDeployFixture;
use Tests\TestCase;

/**
 * Redis が使えないときも、「いまの版」を引けること（master.version ミドルウェアが落ちない）の確認
 *
 * 切り替え予定の一覧は Redis にキャッシュするが、Redis 障害で全 API が 500 にならないよう、
 * キャッシュを使わず DB から直接読む（マスターの全件キャッシュと同じ縮退）。
 * 設計: docs/design/master-distribution/db.md 8.3
 */
class MasterVersionRedisFailureTest extends TestCase
{
    use RefreshMultipleDatabases;

    private const PROBE = '/__master_version_redis_failure_probe';

    private const NOW = '2026-06-01 12:00:00';

    private string $baseDatabase = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDatabase = (string) config('database.connections.master.database');

        ClockUtility::setNow(self::NOW);
        SysDeployFixture::clear();
        SysDeployFixture::insert(2026010101, '2026-05-01 00:00:00', true, $this->baseDatabase);

        Route::middleware(['master.version'])->get(self::PROBE, fn () => response()->json([
            'database' => DB::connection('master')->getDatabaseName(),
        ]));
    }

    protected function tearDown(): void
    {
        Cache::forgetDriver('redis');

        parent::tearDown();
    }

    /**
     * Redis のキャッシュを、すべての操作が例外になるものに差し替える
     */
    private function breakRedis(): void
    {
        Cache::extend('broken-redis', fn () => new Repository(new class implements Store
        {
            public function get($key)
            {
                throw new RuntimeException('Connection refused');
            }

            public function many(array $keys)
            {
                throw new RuntimeException('Connection refused');
            }

            public function put($key, $value, $seconds)
            {
                throw new RuntimeException('Connection refused');
            }

            public function putMany(array $values, $seconds)
            {
                throw new RuntimeException('Connection refused');
            }

            public function increment($key, $value = 1)
            {
                throw new RuntimeException('Connection refused');
            }

            public function decrement($key, $value = 1)
            {
                throw new RuntimeException('Connection refused');
            }

            public function forever($key, $value)
            {
                throw new RuntimeException('Connection refused');
            }

            public function forget($key)
            {
                throw new RuntimeException('Connection refused');
            }

            public function flush()
            {
                throw new RuntimeException('Connection refused');
            }

            public function touch($key, $seconds)
            {
                throw new RuntimeException('Connection refused');
            }

            public function getPrefix()
            {
                return '';
            }
        }));

        config(['cache.stores.redis' => ['driver' => 'broken-redis']]);
        Cache::forgetDriver('redis');
    }

    #[Test]
    public function redisが使えなくても_いまの版を_d_bから直接読める(): void
    {
        $this->breakRedis();

        $deploy = app(SysDeployRepository::class)->selectLatestDownloadable();

        $this->assertNotNull($deploy);
        $this->assertSame(2026010101, $deploy->getDeployKey());
    }

    #[Test]
    public function redisが使えなくても_master_versionを通ったリクエストは版の_d_bを読んで成功する(): void
    {
        $this->breakRedis();

        $this->getJson(self::PROBE)->assertOk()->assertJson(['database' => $this->baseDatabase]);
    }

    #[Test]
    public function redisが使えなくても_idとデプロイキーでの検索は_d_bから読める(): void
    {
        $this->breakRedis();
        $repository = app(SysDeployRepository::class);
        $expected = $repository->selectLatestDownloadable();

        $this->assertSame($expected->getKey(), $repository->selectById($expected->getKey())?->getKey());
        $this->assertSame($expected->getKey(), $repository->selectByDeployKey(2026010101)?->getKey());
    }
}
