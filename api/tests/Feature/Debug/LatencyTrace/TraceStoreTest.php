<?php

declare(strict_types=1);

namespace Tests\Feature\Debug\LatencyTrace;

use App\Debug\LatencyTrace\TraceStore;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TraceStoreTest extends TestCase
{
    #[Test]
    public function 既定の上限は_256kb_ttl_は_120_秒(): void
    {
        $this->assertSame(262144, TraceStore::MAX_BYTES);
        $this->assertSame(120, TraceStore::TTL_SECONDS);
    }

    #[Test]
    public function 上限を超えたら_calls_を後ろから落として_truncated_になる(): void
    {
        $store = new TraceStore($this->app->make(RedisFactory::class));
        $trace = $this->trace(3000);
        $this->assertGreaterThan(TraceStore::MAX_BYTES, strlen((string) json_encode($trace)));

        $json = $store->encode($trace);

        $this->assertLessThanOrEqual(TraceStore::MAX_BYTES, strlen($json));
        /** @var array{truncated: bool, calls: list<array{label: string}>, sections: array<mixed>} $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($decoded['truncated']);
        $this->assertNotEmpty($decoded['calls']);
        $this->assertLessThan(3000, count($decoded['calls']));
        // 前から残る（後ろから落とす）
        $this->assertSame('call-0', $decoded['calls'][0]['label']);
        $this->assertSame('call-'.(count($decoded['calls']) - 1), $decoded['calls'][count($decoded['calls']) - 1]['label']);
        $this->assertCount(4, $decoded['sections']);
    }

    #[Test]
    public function 上限内なら_truncated_は_false_のまま(): void
    {
        $store = new TraceStore($this->app->make(RedisFactory::class));

        /** @var array{truncated: bool, calls: list<mixed>} $decoded */
        $decoded = json_decode($store->encode($this->trace(10)), true, 512, JSON_THROW_ON_ERROR);

        $this->assertFalse($decoded['truncated']);
        $this->assertCount(10, $decoded['calls']);
    }

    #[Test]
    public function 小さい上限でも収まるところまで落とす(): void
    {
        $store = new TraceStore($this->app->make(RedisFactory::class), maxBytes: 2000);

        $json = $store->encode($this->trace(100));

        $this->assertLessThanOrEqual(2000, strlen($json));
        $this->assertStringContainsString('"truncated":true', $json);
    }

    #[Test]
    public function 保存すると_ttl_が付き取得できる(): void
    {
        $store = new TraceStore($this->app->make(RedisFactory::class), ttlSeconds: 60);
        $id = (string) Str::uuid();

        $store->put($id, $this->trace(2));

        $ttl = Redis::connection('cache')->ttl('latency-trace:'.$id);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);
        $this->assertNotNull($store->get($id));
        $this->assertNull($store->get((string) Str::uuid()));
    }

    /**
     * @return array<string, mixed>
     */
    private function trace(int $calls): array
    {
        $list = [];

        for ($i = 0; $i < $calls; $i++) {
            $list[] = [
                'kind' => 'sql', 'start_ms' => 1.0, 'ms' => 1.0, 'connection' => 'shard1',
                'label' => "call-{$i}", 'caller' => 'app/Repositories/Shard/TrxUnitRepository.php:62',
                'stack' => ['app/Domain/Unit/UseCases/LevelUpUseCase.php:40', 'app/Http/Controllers/UnitController.php:30'],
                'result' => null,
            ];
        }

        return [
            'schema' => 1, 'total_ms' => 10.0, 'total_with_terminate_ms' => 12.0, 'memory_peak_bytes' => 1,
            'truncated' => false,
            'sections' => [['kind' => 'boot'], ['kind' => 'routing'], ['kind' => 'response'], ['kind' => 'terminate']],
            'calls' => $list, 'tx' => [],
        ];
    }
}
