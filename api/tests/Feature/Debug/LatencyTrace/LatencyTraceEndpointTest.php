<?php

declare(strict_types=1);

namespace Tests\Feature\Debug\LatencyTrace;

use App\Debug\LatencyTrace\TraceRecorder;
use App\Debug\LatencyTrace\TraceStore;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * X-Latency-Trace: 1 のリクエストを実際に Kernel に通して、保存された JSON を取得ルートから読む。
 */
class LatencyTraceEndpointTest extends TestCase
{
    private const PROBE = 'api/_latency_trace_probe';

    private const MST_KEY = 'mst:nexus-local-master-2026010101-ab12cd34:mst_item:all';

    protected function setUp(): void
    {
        parent::setUp();

        Route::post(self::PROBE, function () {
            $store = Cache::store('redis');

            // マスターのキャッシュ（外れ → SQL → 書き込み）と、2 回目の当たり
            $store->remember(self::MST_KEY, 60, fn () => DB::connection('system')->select('select 1 as a'));
            $store->get(self::MST_KEY);
            $store->get('sys:sys_deploy:schedule');

            // 機密を含むキー（設計 10 節 (3)①）
            $store->put('signup_rate_limit:device:SECRET-DEVICE', 'SECRET-VALUE', 30);
            $store->put('signup_rate_limit:ip:203.0.113.9', 'SECRET-VALUE', 30);
            $store->put('client_nonce:SECRET-NONCE', true, 30);
            $store->put('idempotency:123:0b0cbe6e-6d0e-4a0f-9a7e-3b4f5f6a7b8c:api:x:y', 'SECRET-VALUE', 30);
            $store->put('unknown_key:SECRET', 'SECRET-VALUE', 30);

            // バインド値と直書きの値（②）
            $delta = 9876;
            DB::connection('system')->select('select ? as a', ['secret-xyz']);
            DB::connection('system')->select("select 'secret-literal' as a, 4242 as b");
            DB::connection('system')->select(DB::raw('select 1 + '.$delta.' as c')->getValue(DB::connection('system')->getQueryGrammar()));

            DB::connection('system')->transaction(fn () => DB::connection('system')->select('select 2 as a'));

            foreach (['signup_rate_limit:device:SECRET-DEVICE', 'signup_rate_limit:ip:203.0.113.9', 'client_nonce:SECRET-NONCE', 'idempotency:123:0b0cbe6e-6d0e-4a0f-9a7e-3b4f5f6a7b8c:api:x:y', 'unknown_key:SECRET', self::MST_KEY] as $key) {
                $store->forget($key);
            }

            return response()->json(['ok' => true]);
        });
    }

    #[Test]
    public function ヘッダーが無いときはトレース_id_が付かずリスナーも増えない(): void
    {
        $before = $this->listenerCounts();

        $response = $this->postJson(self::PROBE);

        $response->assertOk();
        $this->assertNull($response->headers->get('X-Latency-Trace-Id'));
        $this->assertFalse($this->app->make(TraceRecorder::class)->isActive());
        $this->assertSame($before, $this->listenerCounts());
    }

    #[Test]
    public function ヘッダーの値が_1_でなければ記録しない(): void
    {
        $before = $this->listenerCounts();

        $response = $this->withHeader('X-Latency-Trace', '0')->postJson(self::PROBE);

        $this->assertNull($response->headers->get('X-Latency-Trace-Id'));
        $this->assertSame($before, $this->listenerCounts());
    }

    #[Test]
    public function ヘッダーありなら_id_が付き保存した_json_に_sql_redis_master_cache_と4区間が入る(): void
    {
        $response = $this->withHeader('X-Latency-Trace', '1')->postJson(self::PROBE);

        $response->assertOk();
        $traceId = (string) $response->headers->get('X-Latency-Trace-Id');
        $this->assertTrue(Str::isUuid($traceId));

        $trace = $this->fetch($traceId);

        // ヘッダー有りは区間のハンドラが入るので schema 2（設計 6.1）
        $this->assertSame(2, $trace['schema']);
        $this->assertFalse($trace['truncated']);
        $this->assertSame(['boot', 'routing', 'response', 'terminate'], array_column($trace['sections'], 'kind'));
        $kinds = array_unique(array_column($trace['calls'], 'kind'));
        sort($kinds);
        $this->assertSame(['master_cache', 'redis', 'sql'], $kinds);
        $this->assertGreaterThan(0, $trace['memory_peak_bytes']);
        $this->assertGreaterThanOrEqual($trace['total_ms'], $trace['total_with_terminate_ms']);
        $this->assertSame(['begin', 'commit'], array_column($trace['tx'], 'event'));

        // remember の外れ（外れ行 → SQL → 書き込み行）と、2 回目の当たり
        $master = array_values(array_filter($trace['calls'], fn (array $c) => $c['kind'] === 'master_cache'));
        $this->assertSame(['miss', null, 'hit'], array_column($master, 'result'));
        $this->assertSame('mst:{db}:mst_item:all', $master[0]['label']);

        // 1 回の Cache 呼び出しが Cache 行と Redis 行の 2 行にならない（二重に数えない）
        $labels = array_column($trace['calls'], 'label');
        $this->assertNotContains('GET mst:{db}:mst_item:all', $labels);
        $this->assertContains('sys:sys_deploy:schedule', $labels);

        // 呼び出し元は相対パス
        foreach ($trace['calls'] as $call) {
            $this->assertStringStartsNotWith('/', (string) $call['caller']);
        }
    }

    #[Test]
    public function 機密はキーにも_sql_にも_json_にも出ない(): void
    {
        $response = $this
            ->withHeader('X-Latency-Trace', '1')
            ->withHeader('Authorization', 'Bearer SECRET-TOKEN')
            ->withHeader('X-Unique-Request-Identifier', 'SECRET-UNIQUE-ID')
            ->postJson(self::PROBE, ['device_id' => 'SECRET-BODY']);

        $traceId = (string) $response->headers->get('X-Latency-Trace-Id');
        $raw = (string) $this->postJson('/api/debug/latency-trace/get', ['trace_id' => $traceId])->getContent();

        foreach (['SECRET', '203.0.113.9', 'secret-xyz', 'secret-literal', '4242', '9876', 'Bearer', base_path()] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw, "{$forbidden} が保存された JSON に含まれている");
        }

        $labels = array_column($this->fetch($traceId)['calls'], 'label');
        $this->assertContains('unknown_key:…', $labels);
        $this->assertContains('signup_rate_limit:device:{device}', $labels);
        $this->assertContains('signup_rate_limit:ip:{ip}', $labels);
        $this->assertContains('client_nonce:{nonce}', $labels);
        $this->assertContains('idempotency:{id}:{uuid}:{path}', $labels);
        $this->assertContains('select ? as a, ? as b', $labels);
    }

    #[Test]
    public function 保存は_redis_に_120_秒以内の_ttl_で_キーは_latency_trace_id(): void
    {
        $response = $this->withHeader('X-Latency-Trace', '1')->postJson(self::PROBE);
        $traceId = (string) $response->headers->get('X-Latency-Trace-Id');

        $ttl = Redis::connection('cache')->ttl(TraceStore::keyFor($traceId));

        $this->assertSame('latency-trace:'.$traceId, TraceStore::keyFor($traceId));
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(120, $ttl);
    }

    #[Test]
    public function 保存の_redis_コマンドは記録に入らない(): void
    {
        $response = $this->withHeader('X-Latency-Trace', '1')->postJson(self::PROBE);
        $trace = $this->fetch((string) $response->headers->get('X-Latency-Trace-Id'));

        foreach ($trace['calls'] as $call) {
            $this->assertStringNotContainsString('latency-trace', (string) $call['label']);
        }
    }

    #[Test]
    public function 続けて記録してもリスナーは増え続けない(): void
    {
        $this->withHeader('X-Latency-Trace', '1')->postJson(self::PROBE);
        $afterFirst = $this->listenerCounts();

        $this->withHeader('X-Latency-Trace', '1')->postJson(self::PROBE);

        $this->assertSame($afterFirst, $this->listenerCounts());
    }

    #[Test]
    public function 取得ルートはメンテナンス_platform_master_version_のグループの外にある(): void
    {
        $route = Route::getRoutes()->getByName('debug.latency-trace.get');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame('api/debug/latency-trace/get', $route->uri());
        $this->assertSame([], array_intersect(['maintenance', 'platform', 'master.version', 'auth.token'], $route->gatherMiddleware()));

        // X-Platform が無くても読める
        $traceId = (string) Str::uuid();
        Redis::connection('cache')->setex(TraceStore::keyFor($traceId), 30, '{"schema":1}');
        $this->withoutHeader('X-Platform')
            ->postJson('/api/debug/latency-trace/get', ['trace_id' => $traceId])
            ->assertOk()
            ->assertExactJson(['schema' => 1]);
    }

    #[Test]
    public function 取得は_uuid_形式だけ受け付け無ければ_404(): void
    {
        foreach ([null, '', '../x', 'latency-trace:x', 'not-a-uuid', ['a'], 123] as $invalid) {
            $this->postJson('/api/debug/latency-trace/get', ['trace_id' => $invalid])->assertStatus(422);
        }

        $this->postJson('/api/debug/latency-trace/get', [])->assertStatus(422);
        $this->postJson('/api/debug/latency-trace/get', ['trace_id' => (string) Str::uuid()])->assertNotFound();
    }

    #[Test]
    public function 取得は読み取っても消さない(): void
    {
        $traceId = (string) Str::uuid();
        Redis::connection('cache')->setex(TraceStore::keyFor($traceId), 30, '{"schema":1}');

        $this->postJson('/api/debug/latency-trace/get', ['trace_id' => $traceId])->assertOk();
        $this->postJson('/api/debug/latency-trace/get', ['trace_id' => $traceId])->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(string $traceId): array
    {
        $response = $this->postJson('/api/debug/latency-trace/get', ['trace_id' => $traceId]);
        $response->assertOk();

        /** @var array<string, mixed> */
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, int>
     */
    private function listenerCounts(): array
    {
        $events = DB::getEventDispatcher();
        $counts = [];

        foreach ([QueryExecuted::class, CommandExecuted::class, CacheHit::class, CacheMissed::class, KeyWritten::class] as $event) {
            $counts[$event] = count($events->getListeners($event));
        }

        return $counts;
    }
}
