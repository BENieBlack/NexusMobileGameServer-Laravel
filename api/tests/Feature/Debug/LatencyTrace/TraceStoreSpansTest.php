<?php

declare(strict_types=1);

namespace Tests\Feature\Debug\LatencyTrace;

use App\Debug\LatencyTrace\TraceStore;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 256 KB の上限で落とす順（設計 6.1）: 葉の区間（0.05 ms 未満）→ 呼び出し → 葉だけの区間。
 */
class TraceStoreSpansTest extends TestCase
{
    #[Test]
    public function 小さい葉の区間を先に落とし_呼び出しの_span_を親に付け替える(): void
    {
        $trace = $this->trace(
            spans: [
                $this->span(1, null, 50.0),
                $this->span(2, 1, 0.01),
                $this->span(3, 2, 0.01),
                $this->span(4, 1, 5.0),
            ],
            calls: [$this->sqlCall('a', 3), $this->sqlCall('b', 4)],
        );
        // 3 → 2 → 1 の順に葉が落ち、呼び出しは最終的に 1 に付け替わる
        $store = new TraceStore($this->app->make(RedisFactory::class), maxBytes: strlen((string) json_encode($trace)) - 10);

        $out = $this->decode($store->encode($trace));

        $this->assertTrue($out['truncated']);
        $this->assertTrue($out['spans_truncated']);
        $this->assertSame([1, 2, 4], array_column($out['spans'], 'id'));
        $this->assertCount(2, $out['calls']);
        // 3 は葉だったので落ち、親の 2 に付け替わる（2 は子を持っていたため同じ回では残る）
        $this->assertSame([2, 4], array_column($out['calls'], 'span'));
    }

    #[Test]
    public function 呼び出しを落としても足りないときは葉の区間だけを後ろから落とす(): void
    {
        $spans = [$this->span(1, null, 100.0)];
        $calls = [];
        for ($i = 2; $i < 400; $i++) {
            $spans[] = $this->span($i, $i === 2 ? 1 : $i - 1, 5.0); // 1 本の深い鎖
        }
        $calls[] = $this->sqlCall('x', 399);
        $trace = $this->trace($spans, $calls);
        $store = new TraceStore($this->app->make(RedisFactory::class), maxBytes: 12000);

        $out = $this->decode($store->encode($trace));

        $this->assertLessThanOrEqual(12000, strlen($store->encode($trace)));
        $this->assertTrue($out['spans_truncated']);
        $this->assertLessThan(399, count($out['spans']));
        // 親を先に落とさない: 残った区間の親は必ず残っている
        $ids = array_column($out['spans'], 'id');
        foreach ($out['spans'] as $span) {
            $this->assertTrue($span['parent'] === null || in_array($span['parent'], $ids, true));
        }
        foreach ($out['calls'] as $call) {
            $this->assertTrue($call['span'] === null || in_array($call['span'], $ids, true));
        }
    }

    #[Test]
    public function 呼び出しが空でも上限を超えるときは区間を落として終わる(): void
    {
        $spans = [$this->span(1, null, 100.0)];
        for ($i = 2; $i < 300; $i++) {
            $spans[] = $this->span($i, 1, 5.0);
        }
        $trace = $this->trace($spans, []);
        $store = new TraceStore($this->app->make(RedisFactory::class), maxBytes: 3000);

        $json = $store->encode($trace);
        $out = $this->decode($json);

        $this->assertLessThanOrEqual(3000, strlen($json));
        $this->assertTrue($out['spans_truncated']);
        $this->assertSame(1, $out['spans'][0]['id']);
    }

    #[Test]
    public function 最上位の区間だけでも超える異常な場合は_spans_を空にして保存を続ける(): void
    {
        $trace = $this->trace([$this->span(1, null, 100.0), $this->span(2, null, 100.0)], [$this->sqlCall('a', 2)]);
        $store = new TraceStore($this->app->make(RedisFactory::class), maxBytes: 200);

        $out = $this->decode($store->encode($trace));

        $this->assertSame([], $out['spans']);
        $this->assertTrue($out['spans_truncated']);
        $this->assertTrue($out['truncated']);
        foreach ($out['calls'] as $call) {
            $this->assertNull($call['span']);
        }
    }

    #[Test]
    public function 上限内なら区間も呼び出しも落とさない(): void
    {
        $trace = $this->trace([$this->span(1, null, 10.0), $this->span(2, 1, 0.01)], [$this->sqlCall('a', 2)]);
        $store = new TraceStore($this->app->make(RedisFactory::class));

        $out = $this->decode($store->encode($trace));

        $this->assertFalse($out['truncated']);
        $this->assertFalse($out['spans_truncated']);
        $this->assertCount(2, $out['spans']);
    }

    #[Test]
    public function schema_1_は区間を持たないので呼び出しだけを落とす(): void
    {
        $calls = [];
        for ($i = 0; $i < 500; $i++) {
            $calls[] = $this->sqlCall("c{$i}", null);
            unset($calls[$i]['span']);
        }
        $trace = $this->trace([], $calls);
        unset($trace['spans'], $trace['spans_truncated']);
        $trace['schema'] = 1;
        $store = new TraceStore($this->app->make(RedisFactory::class), maxBytes: 5000);

        $out = $this->decode($store->encode($trace));

        $this->assertTrue($out['truncated']);
        $this->assertArrayNotHasKey('spans', $out);
    }

    /**
     * @param  list<array<string, mixed>>  $spans
     * @param  list<array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function trace(array $spans, array $calls): array
    {
        return [
            'schema' => 2, 'total_ms' => 10.0, 'total_with_terminate_ms' => 12.0, 'memory_peak_bytes' => 1,
            'truncated' => false, 'spans_truncated' => false, 'spans' => $spans,
            'sections' => [['kind' => 'boot', 'start_ms' => 0.0, 'end_ms' => 1.0]],
            'calls' => $calls, 'tx' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function span(int $id, ?int $parent, float $ms): array
    {
        return ['id' => $id, 'parent' => $parent, 'kind' => 'custom', 'label' => "Domain\\Some\\Service{$id}::run", 'start_ms' => (float) $id, 'ms' => $ms];
    }

    /**
     * @return array<string, mixed>
     */
    private function sqlCall(string $label, ?int $span): array
    {
        return [
            'kind' => 'sql', 'start_ms' => 1.0, 'ms' => 1.0, 'connection' => 'shard1', 'label' => $label,
            'caller' => 'app/Repositories/Shard/TrxUnitRepository.php:62', 'stack' => [], 'result' => null, 'span' => $span,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
