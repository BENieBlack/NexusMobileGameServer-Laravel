<?php

declare(strict_types=1);

namespace Tests\Unit\Debug\LatencyTrace;

use App\Debug\LatencyTrace\CallerResolver;
use App\Debug\LatencyTrace\KeyNormalizer;
use App\Debug\LatencyTrace\SpanRecorder;
use App\Debug\LatencyTrace\SqlNormalizer;
use App\Debug\LatencyTrace\TraceRecorder;
use App\Debug\LatencyTrace\TraceStore;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Nexus\Core\Tracing\SpanProbe;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

/**
 * 区間（schema 2）の記録: 時計の対（microtime と hrtime）・calls[].span・schema の切り替え・ハンドラの付け外し。
 */
class TraceRecorderSpansTest extends TestCase
{
    private const ORIGIN = 1000.0;

    private float $now = 1000.0;

    private int $hr = 9_000_000_000;

    protected function tearDown(): void
    {
        SpanProbe::reset();
        Str::createUuidsNormally();

        parent::tearDown();
    }

    #[Test]
    public function 区間を有効にしていないときは_schema_1_でハンドラも差さない(): void
    {
        $recorder = $this->recorder(false);

        $trace = $recorder->toArray($this->now, 1);

        $this->assertSame(1, $trace['schema']);
        $this->assertArrayNotHasKey('spans', $trace);
        $this->assertArrayNotHasKey('spans_truncated', $trace);
        $this->assertFalse(SpanProbe::isEnabled());
    }

    #[Test]
    public function 区間を有効にすると_schema_2_で_spans_が空でも出る(): void
    {
        $recorder = $this->recorder();

        $trace = $recorder->toArray($this->now, 1);

        $this->assertSame(2, $trace['schema']);
        $this->assertSame([], $trace['spans']);
        $this->assertFalse($trace['spans_truncated']);
        $this->assertTrue(SpanProbe::isEnabled());
    }

    #[Test]
    public function 区間の入れ子と_calls_の_span_を記録する(): void
    {
        $recorder = $this->recorder();

        $leaveA = SpanProbe::enter('controller', 'App\\Http\\Controllers\\AController', 'execute');
        $this->advance(5.0);
        $recorder->recordQuery($this->queryEvent(1.0)); // span 1
        $leaveB = SpanProbe::enter('transaction', 'App\\Domain\\B\\BUseCase', 'executeWithTransaction');
        $this->advance(5.0);
        $recorder->recordQuery($this->queryEvent(2.0)); // span 2
        $this->advance(5.0);
        SpanProbe::leave($leaveB);
        $this->advance(1.0);
        SpanProbe::leave($leaveA);
        $recorder->recordQuery($this->queryEvent(0.5)); // 区間の外

        $trace = $recorder->toArray($this->now, 1);

        $this->assertSame([1, 2], array_column($trace['spans'], 'id'));
        $this->assertSame([null, 1], array_column($trace['spans'], 'parent'));
        $this->assertSame('Http\\Controllers\\AController::execute', $trace['spans'][0]['label']);
        $this->assertSame([1, 2, null], array_column($trace['calls'], 'span'));
    }

    #[Test]
    public function 呼び出しの区間は_microtime_起点でも区間の_start_end_に入る(): void
    {
        $recorder = $this->recorder(offsetMs: 0.0);

        $leave = SpanProbe::enter('repository', 'App\\R', 'm');
        $this->advance(10.0);
        $recorder->recordQuery($this->queryEvent(4.0));
        $this->advance(1.0);
        SpanProbe::leave($leave);

        $trace = $recorder->toArray($this->now, 1);
        $span = $trace['spans'][0];
        $call = $trace['calls'][0];

        $this->assertGreaterThanOrEqual($span['start_ms'] - 0.01, $call['start_ms']);
        $this->assertLessThanOrEqual($span['start_ms'] + $span['ms'] + 0.01, $call['start_ms'] + $call['ms']);
    }

    #[Test]
    public function 閉じていない区間は_finish_で閉じて_truncated_になり_ハンドラを外す(): void
    {
        $recorder = $this->recorder();
        $sequence = $this->sequence($recorder);

        SpanProbe::enter('controller', 'App\\Http\\Controllers\\AController', 'execute');
        $this->advance(3.0);
        $recorder->finish($sequence);

        $this->assertFalse(SpanProbe::isEnabled());
    }

    #[Test]
    public function 閉じていない区間があると_truncated_は_true(): void
    {
        $recorder = $this->recorder();

        SpanProbe::enter('controller', 'App\\Http\\Controllers\\AController', 'execute');
        $this->advance(3.0);
        // finish() と同じ流れ（保存を避け toArray で確かめる）
        $this->spansOf($recorder)->finish();

        $trace = $recorder->toArray($this->now, 1);

        $this->assertTrue($trace['truncated']);
        $this->assertSame(3.0, $trace['spans'][0]['ms']);
    }

    #[Test]
    public function 記録が止まった後のハンドラは区間を作らない(): void
    {
        $recorder = $this->recorder();
        $sequence = $this->sequence($recorder);
        $recorder->finish($sequence);

        $this->assertNull(SpanProbe::enter('controller', 'App\\A', 'b'));
    }

    #[Test]
    public function 区間の_json_の_キーは_schema_2_のサンプルと一致する(): void
    {
        /** @var array<string, mixed> $sample */
        $sample = json_decode((string) file_get_contents(base_path('app/Debug/LatencyTrace/sample-trace-spans.json')), true, 512, JSON_THROW_ON_ERROR);

        $recorder = $this->recorder();
        $leave = SpanProbe::enter('controller', 'App\\Http\\Controllers\\AController', 'execute');
        $this->advance(1.0);
        $recorder->recordQuery($this->queryEvent(0.5));
        SpanProbe::leave($leave);
        $trace = $recorder->toArray($this->now, 1);

        $this->assertSame(2, $sample['schema']);
        $this->assertEqualsCanonicalizing(array_keys($sample), array_keys($trace));
        $this->assertSame(array_keys($sample['spans'][0]), array_keys($trace['spans'][0]));
        $this->assertContains('span', array_keys($trace['calls'][0]));
    }

    #[Test]
    public function readme_は_schema_2_の_キーを書いている(): void
    {
        $readme = (string) file_get_contents(base_path('app/Debug/LatencyTrace/README.md'));

        foreach (['spans_truncated', 'spans[]', 'calls[].span', 'start_ms', 'parent'] as $key) {
            $this->assertStringContainsString($key, $readme);
        }
    }

    #[Test]
    public function begin_は_microtime_と_hrtime_を連続して取り_間で_uuid_生成などをしない(): void
    {
        // 間に別の処理が入ると、区間の時刻が calls（microtime 起点）より早くずれる（設計 4.5.2）
        $log = [];
        Str::createUuidsUsing(function () use (&$log) {
            $log[] = 'uuid';

            return Uuid::uuid4();
        });
        $recorder = new TraceRecorder(
            $this->app,
            new KeyNormalizer,
            new SqlNormalizer,
            new CallerResolver,
            new TraceStore($this->app->make(RedisFactory::class)),
            function () use (&$log): float {
                $log[] = 'clock';

                return $this->now;
            },
            function () use (&$log): int {
                $log[] = 'hrtime';

                return $this->hr;
            },
        );

        $recorder->begin();

        $this->assertSame(['clock', 'hrtime'], array_slice($log, 0, 2));
        $this->assertTrue($recorder->isActive());
    }

    #[Test]
    public function 区間と_tx_の印の包含(): void
    {
        // 包含の性質を見るだけのテスト。時計のずれの回帰を守るのは、上の「begin は microtime と hrtime を連続して取る」
        $recorder = $this->recorder(offsetMs: 0.0);

        $leave = SpanProbe::enter('transaction', 'App\\T', 'run');
        $this->advance(1.0);
        $recorder->recordTransaction('begin');
        $this->advance(1.0);
        $recorder->recordQuery($this->queryEvent(0.5));
        $this->advance(0.5);
        $recorder->recordTransaction('commit');
        SpanProbe::leave($leave);

        $trace = $recorder->toArray($this->now, 1);
        $span = $trace['spans'][0];
        $end = $span['start_ms'] + $span['ms'];

        $this->assertLessThanOrEqual($trace['calls'][0]['start_ms'], $span['start_ms']);
        foreach ($trace['tx'] as $mark) {
            $this->assertGreaterThanOrEqual($span['start_ms'], $mark['at_ms']);
            $this->assertLessThanOrEqual($end + 0.01, $mark['at_ms']);
        }
    }

    #[Test]
    public function 呼び出しの_end_時刻は_backtrace_を取る前に取る_sql_redis_cache(): void
    {
        // 時計を呼んだのが addCall（backtrace の後）ではなく、recordXxx 自身（または recordCache）であること。
        // 深さを決め打ちせず、スタックの関数名の列から nowMs の呼び出し元を取る
        $callers = [];
        $recorder = $this->recorder(clockHook: function () use (&$callers): void {
            $names = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12), 'function');
            $at = array_search('nowMs', $names, true);
            $callers[] = $at === false ? '?' : ($names[$at + 1] ?? '?');
        });
        $callers = [];
        /** @var Connection $connection */
        $connection = Redis::connection('cache');

        $recorder->recordQuery($this->queryEvent(1.0));
        $recorder->recordRedisCommand(new CommandExecuted('get', ['k'], 1.0, $connection));
        $recorder->recordCacheHit(new CacheHit('redis', 'k', 'v')); // get（対応する Redis コマンド無し）
        $recorder->recordRedisCommand(new CommandExecuted('mget', [['a', 'b']], 1.0, $connection));
        $recorder->recordCacheHit(new CacheHit('redis', 'a', 'v')); // many（mget の 1 つ目）
        $recorder->recordCacheHit(new CacheHit('redis', 'b', 'v')); // many（2 つ目。吸収済みの複数キー）

        // recordCacheHit は recordCache を呼ぶ。recordCache の中で、キーの正規化・探索・backtrace の前に取る
        $this->assertSame(['recordQuery', 'recordRedisCommand', 'recordCache', 'recordRedisCommand', 'recordCache', 'recordCache'], $callers);
    }

    private function advance(float $ms): void
    {
        $this->now += $ms / 1000;
        $this->hr += (int) round($ms * 1_000_000);
    }

    private function recorder(bool $spans = true, float $offsetMs = 0.0, ?\Closure $clockHook = null): TraceRecorder
    {
        $recorder = new TraceRecorder(
            $this->app,
            new KeyNormalizer,
            new SqlNormalizer,
            new CallerResolver,
            new TraceStore($this->app->make(RedisFactory::class)),
            function () use ($clockHook): float {
                if ($clockHook !== null) {
                    $clockHook();
                }

                return $this->now;
            },
            fn (): int => $this->hr,
        );
        $this->now = self::ORIGIN;
        $recorder->activate(self::ORIGIN);

        if ($spans) {
            $recorder->enableSpans($offsetMs);
        }

        return $recorder;
    }

    private function sequence(TraceRecorder $recorder): int
    {
        $property = new \ReflectionProperty($recorder, 'runSequence');

        return (int) $property->getValue($recorder);
    }

    private function spansOf(TraceRecorder $recorder): SpanRecorder
    {
        $property = new \ReflectionProperty($recorder, 'spans');
        $spans = $property->getValue($recorder);
        $this->assertInstanceOf(SpanRecorder::class, $spans);

        return $spans;
    }

    private function queryEvent(float $time): QueryExecuted
    {
        return new QueryExecuted('select 1', [], $time, DB::connection('system'));
    }
}
