<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

use Closure;

/**
 * 区間（span）の記録（設計 4.5。schema 2）。1 リクエスト分の状態を持つ。
 *
 * 区間は hrtime(true)（ns）で測る。開始の位置は「begin 時の microtime 起点の ms ＋ (hrtime − begin 時の hrtime)」で出し、
 * 呼び出し（calls[].start_ms。microtime 起点）とずれを持ち込まない。
 * 記録するのはラベル（正規化済み）・種類・時間だけで、値・引数・ファイル・行は持たない。
 */
final class SpanRecorder
{
    /** 区間の件数の上限。超えた分は記録しない（spans_truncated） */
    public const MAX_SPANS = 2000;

    /** これ未満で、子の区間も呼び出しも持たない区間は捨てる（ms） */
    public const MIN_LEAF_MS = 0.05;

    /**
     * @var array<int, array{parent: ?int, kind: string, label: string, start_ns: int, end_ns: ?int, ms: float, has_child: bool, has_call: bool}>
     */
    private array $spans = [];

    /** @var list<int> 開いている区間の id（末尾が最も内側） */
    private array $open = [];

    private int $nextId = 1;

    private bool $overflowed = false;

    private bool $unclosed = false;

    /** @var Closure(): int */
    private readonly Closure $hrtime;

    /**
     * @param  float  $beginOffsetMs  begin 時点の「microtime − 起点」（ms。丸め前）
     * @param  int  $beginHrtime  begin 時点の hrtime(true)
     * @param  (Closure(): int)|null  $hrtime  hrtime(true) 相当。テストで差し替える
     */
    public function __construct(
        private readonly SpanLabelNormalizer $labels,
        private readonly float $beginOffsetMs,
        private readonly int $beginHrtime,
        ?Closure $hrtime = null,
    ) {
        $this->hrtime = $hrtime ?? static fn (): int => hrtime(true);
    }

    /**
     * 区間を始める。上限を超えたときは記録せず null。
     *
     * @return (Closure(): void)|null 終了時に呼ぶ closure
     */
    public function enter(string $kind, string $label): ?Closure
    {
        if (count($this->spans) >= self::MAX_SPANS) {
            $this->overflowed = true;

            return null;
        }

        $id = $this->nextId++;
        $this->spans[$id] = [
            'parent' => $this->currentId(),
            'kind' => $kind,
            'label' => $this->labels->normalize($label),
            'start_ns' => ($this->hrtime)(),
            'end_ns' => null,
            'ms' => 0.0,
            'has_child' => false,
            'has_call' => false,
        ];
        $this->open[] = $id;

        return fn () => $this->leave($id);
    }

    /** 開いている最も内側の区間の id（呼び出しの span） */
    public function currentId(): ?int
    {
        return $this->open === [] ? null : $this->open[count($this->open) - 1];
    }

    /** 呼び出しがこの区間に属した（葉でも捨てない） */
    public function markCall(?int $id): void
    {
        if ($id !== null && isset($this->spans[$id])) {
            $this->spans[$id]['has_call'] = true;
        }
    }

    private function leave(int $id): void
    {
        if (! isset($this->spans[$id]) || $this->spans[$id]['end_ns'] !== null) {
            return;
        }

        // 入れ子が崩れたとき（通常は起きない）内側の開いたままの区間も閉じる
        while ($this->open !== []) {
            $top = array_pop($this->open);
            $this->close($top, ($this->hrtime)());

            if ($top === $id) {
                break;
            }
        }
    }

    private function close(int $id, int $now): void
    {
        $span = &$this->spans[$id];
        $span['end_ns'] = $now;
        $span['ms'] = round(($now - $span['start_ns']) / 1_000_000, 2);

        if ($span['ms'] < self::MIN_LEAF_MS && ! $span['has_child'] && ! $span['has_call']) {
            unset($span);
            unset($this->spans[$id]);

            return;
        }

        $parent = $span['parent'];
        unset($span);

        if ($parent !== null && isset($this->spans[$parent])) {
            $this->spans[$parent]['has_child'] = true;
        }
    }

    /**
     * 終了時（finish）に閉じていない区間をその時刻で閉じる。exit・致命的エラーの分。
     */
    public function finish(): void
    {
        $now = ($this->hrtime)();

        while ($this->open !== []) {
            $id = array_pop($this->open);
            $this->unclosed = true;
            $this->close($id, $now);
        }
    }

    /** 閉じていない区間があって finish() で閉じたか（trace の truncated にする） */
    public function hadUnclosed(): bool
    {
        return $this->unclosed;
    }

    public function overflowed(): bool
    {
        return $this->overflowed;
    }

    /**
     * @return list<array{id: int, parent: ?int, kind: string, label: string, start_ms: float, ms: float}>
     */
    public function toArray(): array
    {
        $out = [];
        ksort($this->spans);

        foreach ($this->spans as $id => $span) {
            if ($span['end_ns'] === null) {
                continue;
            }

            $out[] = [
                'id' => $id,
                // 親が捨てられることは無い（子を持つ区間は捨てない）が、念のため存在しない親は null
                'parent' => $span['parent'] !== null && isset($this->spans[$span['parent']]) ? $span['parent'] : null,
                'kind' => $span['kind'],
                'label' => $span['label'],
                'start_ms' => round($this->beginOffsetMs + ($span['start_ns'] - $this->beginHrtime) / 1_000_000, 2),
                'ms' => $span['ms'],
            ];
        }

        return $out;
    }
}
