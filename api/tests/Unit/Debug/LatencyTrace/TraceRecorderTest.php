<?php

declare(strict_types=1);

namespace Tests\Unit\Debug\LatencyTrace;

use App\Debug\LatencyTrace\CallerResolver;
use App\Debug\LatencyTrace\KeyNormalizer;
use App\Debug\LatencyTrace\SqlNormalizer;
use App\Debug\LatencyTrace\TraceRecorder;
use App\Debug\LatencyTrace\TraceStore;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 記録の規則（start_ms の逆算・Cache イベントと Redis コマンドの束ね・区間）を固定する。
 * 時計は差し替え、起点を 1000.0 秒にして ms で比べる。
 */
class TraceRecorderTest extends TestCase
{
    private const ORIGIN = 1000.0;

    private float $now = 1000.0;

    private string $prefix = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix = (string) config('cache.prefix');
    }

    #[Test]
    public function start_ms_は終了通知の時刻から_time_を引いて求める(): void
    {
        $recorder = $this->recorder();
        $this->at(150.0);

        $recorder->recordQuery($this->queryEvent('select 1', 20.0));

        $call = $this->trace($recorder)['calls'][0];
        $this->assertSame('sql', $call['kind']);
        $this->assertSame(130.0, $call['start_ms']);
        $this->assertSame(20.0, $call['ms']);
        $this->assertSame('system', $call['connection']);
    }

    #[Test]
    public function 開始がマイナスになる通知は_0_に丸める(): void
    {
        $recorder = $this->recorder();
        $this->at(5.0);

        $recorder->recordQuery($this->queryEvent('select 1', 20.0));

        $this->assertSame(0.0, $this->trace($recorder)['calls'][0]['start_ms']);
    }

    #[Test]
    public function 記録するのはヘッダーの値が_1_のリクエストだけ(): void
    {
        $recorder = $this->makeRecorder();

        $this->assertTrue($recorder->shouldRecord(Request::create('/x', 'POST', server: ['HTTP_X_LATENCY_TRACE' => '1'])));
        $this->assertFalse($recorder->shouldRecord(Request::create('/x', 'POST', server: ['HTTP_X_LATENCY_TRACE' => '0'])));
        $this->assertFalse($recorder->shouldRecord(Request::create('/x', 'POST')));
    }

    #[Test]
    public function 起点は_laravel_start_次に_request_time_float_次に開始時刻(): void
    {
        $this->assertSame(10.0, TraceRecorder::resolveOrigin(10.0, 20.0, 30.0));
        $this->assertSame(20.0, TraceRecorder::resolveOrigin(null, 20.0, 30.0));
        $this->assertSame(30.0, TraceRecorder::resolveOrigin(null, null, 30.0));
    }

    #[Test]
    public function マスターの当たりは_cache_イベントと_get_が1行になり時間は_get_の_time(): void
    {
        $recorder = $this->recorder();
        $key = 'mst:nexus-local-master-2026010101-ab12:mst_item:all';

        $this->at(41.0);
        $recorder->recordRedisCommand($this->command('get', [$this->prefix.$key], 0.6));
        $recorder->recordCacheHit(new CacheHit('redis', $key, 'dummy'));

        $calls = $this->trace($recorder)['calls'];
        $this->assertCount(1, $calls);
        $this->assertSame('master_cache', $calls[0]['kind']);
        $this->assertSame('mst:{db}:mst_item:all', $calls[0]['label']);
        $this->assertSame('hit', $calls[0]['result']);
        $this->assertSame(0.6, $calls[0]['ms']);
        $this->assertSame(40.4, $calls[0]['start_ms']);
        $this->assertSame('cache', $calls[0]['connection']);
    }

    #[Test]
    public function remember_の外れは外れ行_sql_書き込み行の3行になる(): void
    {
        $recorder = $this->recorder();
        $key = 'mst:nexus-local-master-2026010101-ab12:mst_item:all';

        $this->at(10.0);
        $recorder->recordRedisCommand($this->command('get', [$this->prefix.$key], 0.5));
        $recorder->recordCacheMissed(new CacheMissed('redis', $key));
        $this->at(30.0);
        $recorder->recordQuery($this->queryEvent('select * from `mst_item`', 15.0, 'master'));
        $this->at(31.0);
        $recorder->recordRedisCommand($this->command('setex', [$this->prefix.$key, 3600, 'SECRET-VALUE'], 0.4));
        $recorder->recordKeyWritten(new KeyWritten('redis', $key, 'SECRET-VALUE', 3600));

        $calls = $this->trace($recorder)['calls'];
        $this->assertSame(['master_cache', 'sql', 'master_cache'], array_column($calls, 'kind'));
        $this->assertSame('miss', $calls[0]['result']);
        $this->assertSame(0.5, $calls[0]['ms']);
        $this->assertNull($calls[2]['result']);
        $this->assertSame(0.4, $calls[2]['ms']);
        $this->assertSame('mst:{db}:mst_item:all', $calls[2]['label']);
    }

    #[Test]
    public function キーを持たない_redis_コマンドはコマンド名だけ_キーのあるものは正規化したキー付き(): void
    {
        $recorder = $this->recorder();
        $this->at(10.0);

        $recorder->recordRedisCommand($this->command('eval', ['return 1', [$this->prefix.'player_request:42', 'OWNER-SECRET'], 1], 0.1));
        $recorder->recordRedisCommand($this->command('set', [$this->prefix.'player_request:42', 'OWNER-SECRET', ['NX', 'EX' => 5]], 0.1));
        $recorder->recordRedisCommand($this->command('incrby', [$this->prefix.'throttle_auth:sign_in:ip:203.0.113.9', 1], 0.1));

        $calls = $this->trace($recorder)['calls'];
        $this->assertSame(['EVAL', 'SET player_request:{id}', 'INCRBY throttle_auth:sign_in:ip:{ip}'], array_column($calls, 'label'));
        $json = json_encode($calls, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('OWNER-SECRET', $json);
        $this->assertStringNotContainsString('203.0.113.9', $json);
    }

    #[Test]
    public function eval_の_add_は_cache_イベントが無いので_redis_の1行のまま(): void
    {
        $recorder = $this->recorder();
        $this->at(10.0);

        $recorder->recordRedisCommand($this->command('eval', ['return 1', [$this->prefix.'idempotency:1:u:p', 'v', 30], 1], 0.2));

        $calls = $this->trace($recorder)['calls'];
        $this->assertCount(1, $calls);
        $this->assertSame('redis', $calls[0]['kind']);
        $this->assertSame('EVAL', $calls[0]['label']);
    }

    #[Test]
    public function mget_は時間を最初のキーだけが持ち二重に数えない(): void
    {
        $recorder = $this->recorder();
        $this->at(10.0);

        $recorder->recordRedisCommand($this->command('mget', [[$this->prefix.'sys:t:a', $this->prefix.'sys:t:b']], 0.8));
        $recorder->recordCacheMissed(new CacheMissed('redis', 'sys:t:a'));
        $recorder->recordCacheHit(new CacheHit('redis', 'sys:t:b', 'x'));

        $calls = $this->trace($recorder)['calls'];
        $this->assertCount(2, $calls);
        $this->assertEqualsWithDelta(0.8, array_sum(array_column($calls, 'ms')), 0.001);
        $this->assertSame(['miss', 'hit'], array_column($calls, 'result'));
        $this->assertSame($calls[0]['start_ms'], $calls[1]['start_ms']);
    }

    #[Test]
    public function 対応する_redis_コマンドが無い_cache_イベントは時間_0_の1行(): void
    {
        $recorder = $this->recorder();
        $this->at(10.0);

        $recorder->recordCacheHit(new CacheHit('array', 'sys:sys_deploy:schedule', 'x'));

        $call = $this->trace($recorder)['calls'][0];
        $this->assertSame('redis', $call['kind']);
        $this->assertSame('sys:sys_deploy:schedule', $call['label']);
        $this->assertSame(0.0, $call['ms']);
        $this->assertSame('hit', $call['result']);
    }

    #[Test]
    public function 区間は_boot_routing_response_terminate_の4つで境目がつながる(): void
    {
        $recorder = $this->recorder();
        $this->at(0.0);
        $this->at(21.4);
        $recorder->markBooted();
        $this->at(24.0);
        $recorder->recordRouteMatched();
        $this->at(131.0);
        $handled = new RequestHandled(request(), response('x'));
        $recorder->recordRequestHandled($handled);
        $this->at(142.3);

        $trace = $this->trace($recorder);

        $this->assertSame(131.0, $trace['total_ms']);
        $this->assertSame(142.3, $trace['total_with_terminate_ms']);
        $this->assertSame([
            ['kind' => 'boot', 'start_ms' => 0.0, 'end_ms' => 21.4],
            ['kind' => 'routing', 'start_ms' => 21.4, 'end_ms' => 24.0],
            ['kind' => 'response', 'start_ms' => 24.0, 'end_ms' => 131.0],
            ['kind' => 'terminate', 'start_ms' => 131.0, 'end_ms' => 142.3],
        ], $trace['sections']);
        $this->assertSame($recorder->traceId(), $handled->response->headers->get(TraceRecorder::RESPONSE_HEADER));
    }

    #[Test]
    public function ルートが決まらなかった場合も区間が逆戻りしない(): void
    {
        $recorder = $this->recorder();
        $this->at(20.0);
        $recorder->markBooted();
        $this->at(50.0);
        $recorder->recordRequestHandled(new RequestHandled(request(), response('x')));
        $this->at(60.0);

        $sections = $this->trace($recorder)['sections'];

        $this->assertSame(['boot' => 20.0, 'routing' => 50.0, 'response' => 50.0, 'terminate' => 60.0], array_column($sections, 'end_ms', 'kind'));
        $this->assertSame(0.0, $sections[2]['end_ms'] - $sections[2]['start_ms']);
    }

    #[Test]
    public function トランザクションの印は_begin_commit_rollback_と時刻(): void
    {
        $recorder = $this->recorder();

        $this->at(80.0);
        $recorder->recordTransaction('begin');
        $this->at(95.2);
        $recorder->recordTransaction('commit');
        $recorder->recordTransaction('rollback');

        $this->assertSame([
            ['event' => 'begin', 'at_ms' => 80.0],
            ['event' => 'commit', 'at_ms' => 95.2],
            ['event' => 'rollback', 'at_ms' => 95.2],
        ], $this->trace($recorder)['tx']);
    }

    #[Test]
    public function 記録を始める前と止めた後のイベントは捨てる(): void
    {
        $recorder = $this->makeRecorder();
        $recorder->recordQuery($this->queryEvent('select 1', 1.0));
        $recorder->recordRedisCommand($this->command('get', ['x'], 1.0));
        $recorder->recordTransaction('begin');

        $recorder->activate(self::ORIGIN);
        $recorder->finish(1);
        $recorder->recordQuery($this->queryEvent('select 2', 1.0));

        $this->assertFalse($recorder->isActive());
        $this->assertSame([], $this->trace($recorder)['calls']);
        $this->assertSame([], $this->trace($recorder)['tx']);
    }

    #[Test]
    public function 呼び出し元は相対パスで絶対パスを含まない(): void
    {
        $recorder = $this->recorder();
        $this->at(10.0);

        $recorder->recordQuery($this->queryEvent('select 1', 1.0));

        $call = $this->trace($recorder)['calls'][0];
        $this->assertStringStartsWith('tests/Unit/Debug/LatencyTrace/TraceRecorderTest.php:', (string) $call['caller']);
        $this->assertStringNotContainsString(base_path(), json_encode($call, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function sql_のバインド値と直書きの値は保存されない(): void
    {
        $recorder = $this->recorder();
        $this->at(10.0);

        $event = new QueryExecuted(
            "update `trx_x` set `n` = n + 777 where `name` = 'secret-xyz' and `id` = ?",
            ['secret-xyz-binding'],
            1.0,
            DB::connection('system'),
        );
        $recorder->recordQuery($event);

        $json = json_encode($this->trace($recorder), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('secret-xyz', $json);
        $this->assertStringNotContainsString('777', $json);
        $this->assertStringContainsString('update `trx_x` set `n` = n + ? where `name` = ? and `id` = ?', $json);
    }

    #[Test]
    public function 実際の_redis_接続でも_set_event_dispatcher_で全コマンドが取れる(): void
    {
        // TestCase::setUp が先に cache 接続を作っている状態でも、begin() が既存接続へ dispatcher を渡して取れること
        $recorder = $this->makeRecorder();
        $recorder->begin();

        Redis::connection('cache')->set('latency-trace-test:a', 'SECRET-VALUE');
        Redis::connection('cache')->get('latency-trace-test:a');
        Redis::connection('default')->get('latency-trace-test:a');
        Redis::connection('cache')->del('latency-trace-test:a');

        $labels = array_column($this->trace($recorder)['calls'], 'label');
        $connections = array_column($this->trace($recorder)['calls'], 'connection');
        $this->assertSame(['SET …', 'GET …', 'GET …', 'DEL …'], $labels);
        $this->assertSame(['cache', 'cache', 'default', 'cache'], $connections);
        $this->assertStringNotContainsString('SECRET-VALUE', json_encode($this->trace($recorder), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function 件数の上限を超えたら_truncated_で以降は記録しない(): void
    {
        $recorder = $this->recorder();
        $this->at(10.0);

        for ($i = 0; $i < TraceRecorder::MAX_ENTRIES + 10; $i++) {
            $recorder->recordQuery($this->queryEvent('select 1', 0.01));
            $recorder->recordTransaction('begin');
        }

        $trace = $this->trace($recorder);
        $this->assertCount(TraceRecorder::MAX_ENTRIES, $trace['calls']);
        $this->assertCount(TraceRecorder::MAX_ENTRIES, $trace['tx']);
        $this->assertTrue($trace['truncated']);
    }

    #[Test]
    public function 上限に達しても_cache_イベントと_redis_コマンドの処理は壊れない(): void
    {
        $recorder = $this->recorder();
        $this->at(10.0);

        for ($i = 0; $i < TraceRecorder::MAX_ENTRIES; $i++) {
            $recorder->recordRedisCommand($this->command('get', [$this->prefix.'sys:t:k'.$i], 0.01));
        }

        // 上限を超えたコマンドは記録されず、対応する Cache イベントは行を足さずに済む（例外にならない）
        $recorder->recordRedisCommand($this->command('get', [$this->prefix.'sys:t:over'], 0.01));
        $recorder->recordCacheHit(new CacheHit('redis', 'sys:t:over', 'x'));

        $this->assertTrue($this->trace($recorder)['truncated']);
    }

    #[Test]
    public function 未吸収のコマンドが大量にあっても_cache_イベントの探索は窓で打ち切る(): void
    {
        $recorder = $this->recorder();
        $this->at(10.0);

        $recorder->recordRedisCommand($this->command('get', [$this->prefix.'sys:t:old'], 0.01));
        for ($i = 0; $i < 1000; $i++) {
            $recorder->recordRedisCommand($this->command('get', [$this->prefix.'sys:t:k'.$i], 0.01));
        }

        $before = count($this->trace($recorder)['calls']);
        $started = microtime(true);
        for ($i = 0; $i < 1000; $i++) {
            // 窓の外（先頭）にあるコマンドは見つからず、別の行として足される
            $recorder->recordCacheHit(new CacheHit('redis', 'sys:t:old', 'x'));
        }

        $this->assertLessThan(2.0, microtime(true) - $started);
        $this->assertSame($before + 1000, count($this->trace($recorder)['calls']));
    }

    #[Test]
    public function スキーマはサンプル_json_とキーが一致する(): void
    {
        /** @var array<string, mixed> $sample */
        $sample = json_decode((string) file_get_contents(base_path('app/Debug/LatencyTrace/sample-trace.json')), true, 512, JSON_THROW_ON_ERROR);

        $recorder = $this->recorder();
        $this->at(10.0);
        $recorder->recordQuery($this->queryEvent('select 1', 1.0));
        $recorder->recordTransaction('begin');
        $trace = $this->trace($recorder);

        $this->assertSame(array_keys($sample), array_keys($trace));
        $this->assertSame(array_keys($sample['sections'][0]), array_keys($trace['sections'][0]));
        $this->assertSame(array_keys($sample['calls'][0]), array_keys($trace['calls'][0]));
        $this->assertSame(array_keys($sample['tx'][0]), array_keys($trace['tx'][0]));
        $this->assertSame(1, $sample['schema']);
        $this->assertSame(['boot', 'routing', 'response', 'terminate'], array_column($sample['sections'], 'kind'));
    }

    private function at(float $ms): void
    {
        $this->now = self::ORIGIN + $ms / 1000;
    }

    private function makeRecorder(): TraceRecorder
    {
        $clock = fn (): float => $this->now;

        return new TraceRecorder(
            $this->app,
            new KeyNormalizer,
            new SqlNormalizer,
            new CallerResolver,
            new TraceStore($this->app->make(RedisFactory::class)),
            $clock,
        );
    }

    private function recorder(): TraceRecorder
    {
        $recorder = $this->makeRecorder();
        $this->now = self::ORIGIN;
        $recorder->activate(self::ORIGIN);

        return $recorder;
    }

    /**
     * @return array<string, mixed>
     */
    private function trace(TraceRecorder $recorder): array
    {
        return $recorder->toArray($this->now, 1024);
    }

    private function queryEvent(string $sql, float $time, string $connection = 'system'): QueryExecuted
    {
        return new QueryExecuted($sql, [], $time, DB::connection($connection));
    }

    /**
     * @param  array<mixed>  $parameters
     */
    private function command(string $command, array $parameters, float $time): CommandExecuted
    {
        /** @var Connection $connection */
        $connection = Redis::connection('cache');

        return new CommandExecuted($command, $parameters, $time, $connection);
    }
}
