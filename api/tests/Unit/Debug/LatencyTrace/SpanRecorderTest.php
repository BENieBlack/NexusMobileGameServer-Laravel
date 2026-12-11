<?php

declare(strict_types=1);

namespace Tests\Unit\Debug\LatencyTrace;

use App\Debug\LatencyTrace\SpanLabelNormalizer;
use App\Debug\LatencyTrace\SpanRecorder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 区間の記録の規則。hrtime は差し替えて ns で進める。
 */
class SpanRecorderTest extends TestCase
{
    private int $hr = 5_000_000_000;

    #[Test]
    public function 入れ子の_parent_id_と開始位置を記録する(): void
    {
        $recorder = $this->recorder(offsetMs: 30.0);

        $leaveController = $recorder->enter('controller', 'App\\Http\\Controllers\\XController::execute');
        $this->advanceMs(0.5);
        $leaveUseCase = $recorder->enter('usecase', 'App\\Domain\\X\\XUseCase::handle');
        $this->advanceMs(10.0);
        $leaveUseCase();
        $this->advanceMs(2.0);
        $leaveController();

        $spans = $recorder->toArray();

        $this->assertSame([
            ['id' => 1, 'parent' => null, 'kind' => 'controller', 'label' => 'Http\\Controllers\\XController::execute', 'start_ms' => 30.0, 'ms' => 12.5],
            ['id' => 2, 'parent' => 1, 'kind' => 'usecase', 'label' => 'Domain\\X\\XUseCase::handle', 'start_ms' => 30.5, 'ms' => 10.0],
        ], $spans);
    }

    #[Test]
    public function 区間には_file_や_caller_を持たせない(): void
    {
        $recorder = $this->recorder();
        $leave = $recorder->enter('custom', 'App\\A::b');
        $this->advanceMs(1);
        $leave();

        $this->assertSame(['id', 'parent', 'kind', 'label', 'start_ms', 'ms'], array_keys($recorder->toArray()[0]));
    }

    #[Test]
    public function self_time_は親の_ms_から子の_ms_の合計を引いた非負の値になる(): void
    {
        $recorder = $this->recorder();
        $outer = $recorder->enter('controller', 'App\\A::a');
        $this->advanceMs(1.0);
        $c1 = $recorder->enter('usecase', 'App\\B::b');
        $this->advanceMs(4.0);
        $c1();
        $this->advanceMs(0.5);
        $c2 = $recorder->enter('repository', 'App\\C::c');
        $this->advanceMs(2.0);
        $c2();
        $this->advanceMs(1.0);
        $outer();

        $spans = $recorder->toArray();
        $children = array_sum(array_column(array_filter($spans, fn (array $s) => $s['parent'] === 1), 'ms'));

        $this->assertSame(8.5, $spans[0]['ms']);
        $this->assertSame(6.0, $children);
        $this->assertEqualsWithDelta(2.5, $spans[0]['ms'] - $children, 0.001);
    }

    #[Test]
    public function _0_05ms_未満で子も呼び出しも持たない区間は捨てる(): void
    {
        $recorder = $this->recorder();
        $outer = $recorder->enter('controller', 'App\\A::a');
        $tiny = $recorder->enter('repository', 'App\\B::b');
        $this->advanceNs(40_000);
        $tiny();
        $withCall = $recorder->enter('repository', 'App\\C::c');
        $recorder->markCall($recorder->currentId());
        $this->advanceNs(40_000);
        $withCall();
        $this->advanceMs(1.0);
        $outer();

        $spans = $recorder->toArray();

        // id 2 は欠番。呼び出しを持つ短い区間は残る
        $this->assertSame([1, 3], array_column($spans, 'id'));
        $this->assertSame([null, 1], array_column($spans, 'parent'));
    }

    #[Test]
    public function 短くても子を持つ親は捨てない(): void
    {
        $recorder = $this->recorder();
        $outer = $recorder->enter('controller', 'App\\A::a');
        $child = $recorder->enter('usecase', 'App\\B::b');
        $this->advanceMs(0.2);
        $child();
        $outer();

        $this->assertSame([1, 2], array_column($recorder->toArray(), 'id'));
    }

    #[Test]
    public function current_id_は開いている最も内側の区間(): void
    {
        $recorder = $this->recorder();
        $this->assertNull($recorder->currentId());

        $a = $recorder->enter('controller', 'App\\A::a');
        $this->assertSame(1, $recorder->currentId());
        $b = $recorder->enter('usecase', 'App\\B::b');
        $this->assertSame(2, $recorder->currentId());
        $b();
        $this->assertSame(1, $recorder->currentId());
        $a();
        $this->assertNull($recorder->currentId());
    }

    #[Test]
    public function 件数の上限を超えた区間は記録せず_overflowed_になる(): void
    {
        $recorder = $this->recorder();
        $outer = $recorder->enter('controller', 'App\\A::a');

        for ($i = 0; $i < SpanRecorder::MAX_SPANS + 10; $i++) {
            $leave = $recorder->enter('custom', 'App\\B::b');

            if ($leave !== null) {
                $this->advanceMs(0.1);
                $leave();
            }
        }

        $this->advanceMs(0.1);
        $outer();

        $this->assertTrue($recorder->overflowed());
        $this->assertCount(SpanRecorder::MAX_SPANS, $recorder->toArray());
    }

    #[Test]
    public function 閉じていない区間は_finish_で閉じて_unclosed_になる(): void
    {
        $recorder = $this->recorder();
        $recorder->enter('controller', 'App\\A::a');
        $this->advanceMs(1.0);
        $recorder->enter('usecase', 'App\\B::b');
        $this->advanceMs(2.0);

        $recorder->finish();

        $this->assertTrue($recorder->hadUnclosed());
        $spans = $recorder->toArray();
        $this->assertSame([3.0, 2.0], array_column($spans, 'ms'));
    }

    #[Test]
    public function 正常に閉じていれば_finish_しても_unclosed_にならない(): void
    {
        $recorder = $this->recorder();
        $leave = $recorder->enter('controller', 'App\\A::a');
        $this->advanceMs(1.0);
        $leave();
        $recorder->finish();

        $this->assertFalse($recorder->hadUnclosed());
    }

    #[Test]
    public function ラベルは正規化される(): void
    {
        $recorder = $this->recorder();
        $leave = $recorder->enter('custom', '/Users/someone/x.php'); // private-info:allow（テスト入力の例示。実在のパスではない）
        $this->advanceMs(1.0);
        $leave();

        $this->assertSame('…', $recorder->toArray()[0]['label']);
    }

    private function advanceMs(float $ms): void
    {
        $this->hr += (int) round($ms * 1_000_000);
    }

    private function advanceNs(int $ns): void
    {
        $this->hr += $ns;
    }

    private function recorder(float $offsetMs = 0.0): SpanRecorder
    {
        return new SpanRecorder(new SpanLabelNormalizer, $offsetMs, $this->hr, fn (): int => $this->hr);
    }
}
