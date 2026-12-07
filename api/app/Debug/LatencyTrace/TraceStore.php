<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

use Illuminate\Contracts\Redis\Factory as RedisFactory;

/**
 * トレースを Redis に短時間置く（キー `latency-trace:{id}`、TTL 120 秒、1 件 256 KB まで）。
 *
 * 上限を超えるときは区間・呼び出しを落として `truncated: true` にする（順は encode() のコメント）。
 * ここで書く Redis コマンドは記録しない（記録を止めてから呼ぶ。TraceRecorder が保証する）。
 */
final class TraceStore
{
    public const KEY_PREFIX = 'latency-trace:';

    public const TTL_SECONDS = 120;

    public const MAX_BYTES = 262144;

    public function __construct(
        private readonly RedisFactory $redis,
        private readonly string $connection = 'cache',
        private readonly int $ttlSeconds = self::TTL_SECONDS,
        private readonly int $maxBytes = self::MAX_BYTES,
    ) {}

    public static function keyFor(string $traceId): string
    {
        return self::KEY_PREFIX.$traceId;
    }

    /**
     * @param  array<string, mixed>  $trace
     */
    public function put(string $traceId, array $trace): void
    {
        $this->redis->connection($this->connection)->setex(self::keyFor($traceId), $this->ttlSeconds, $this->encode($trace));
    }

    public function get(string $traceId): ?string
    {
        $value = $this->redis->connection($this->connection)->get(self::keyFor($traceId));

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * 上限に収まる JSON にする。落とす順（設計 6.1）:
     * ① 0.05 ms 未満の葉の区間 → ② 呼び出し（calls）を後ろから → ③ 区間を後ろから葉だけ（親を先に落とさない）。
     * 落としたら `truncated: true`（区間を落としたら `spans_truncated: true` も）。
     * 葉の区間を落とすときは、その区間を span に持つ呼び出しの span を親の id に付け替える。
     * 最後は最上位の区間だけが残り、それでも超えるときは `spans: []` にして保存を続ける（失敗させない）。
     *
     * @param  array<string, mixed>  $trace
     */
    public function encode(array $trace): string
    {
        $json = $this->json($trace);

        if (strlen($json) <= $this->maxBytes) {
            return $json;
        }

        $trace['truncated'] = true;
        $hasSpans = is_array($trace['spans'] ?? null);

        if ($hasSpans) {
            // ① 0.05 ms 未満の葉の区間
            $trace = $this->dropSpans($trace, fn (array $span): bool => (float) ($span['ms'] ?? 0.0) < SpanRecorder::MIN_LEAF_MS, PHP_INT_MAX);
            $json = $this->json($trace);

            if (strlen($json) <= $this->maxBytes) {
                return $json;
            }
        }

        // ② 呼び出しを後ろから
        $calls = is_array($trace['calls'] ?? null) ? array_values($trace['calls']) : [];

        while ($calls !== []) {
            // 超過の割合で一気に落とし、残りは 1 割ずつ詰める（件数が多くても繰り返しを少なくする）
            $keep = (int) floor(count($calls) * min(0.9, $this->maxBytes / strlen($json)));
            $calls = array_slice($calls, 0, max(0, min($keep, count($calls) - 1)));
            $trace['calls'] = $calls;
            $json = $this->json($trace);

            if (strlen($json) <= $this->maxBytes) {
                return $json;
            }
        }

        if (! $hasSpans) {
            return $json;
        }

        // ③ 区間を後ろから葉だけ（最上位だけになるまで）
        while (strlen($json) > $this->maxBytes) {
            /** @var list<array<string, mixed>> $spans */
            $spans = $trace['spans'];
            $limit = max(1, (int) ceil(count($spans) * 0.1));
            $before = count($spans);
            $trace = $this->dropSpans($trace, static fn (array $span): bool => $span['parent'] !== null, $limit);

            if (count($trace['spans']) === $before) {
                // 最上位だけが残ってもまだ大きい（異常）。区間を全部外して保存を続ける
                $trace['spans'] = [];
                $trace['spans_truncated'] = true;

                // 区間が無いので、呼び出しの span も存在しない id のまま残さない
                if (is_array($trace['calls'] ?? null)) {
                    foreach ($trace['calls'] as $i => $call) {
                        if (is_array($call) && array_key_exists('span', $call)) {
                            $trace['calls'][$i]['span'] = null;
                        }
                    }
                }
                $json = $this->json($trace);

                break;
            }

            $json = $this->json($trace);
        }

        return $json;
    }

    /**
     * 条件に合う葉の区間を、後ろ（id の大きい方）から最大 $limit 件落とす。呼び出しの span は親に付け替える。
     *
     * @param  array<string, mixed>  $trace
     * @param  callable(array<string, mixed>): bool  $match
     * @return array<string, mixed>
     */
    private function dropSpans(array $trace, callable $match, int $limit): array
    {
        /** @var list<array<string, mixed>> $spans */
        $spans = array_values(is_array($trace['spans'] ?? null) ? $trace['spans'] : []);

        $parents = [];
        foreach ($spans as $span) {
            if ($span['parent'] !== null) {
                $parents[$span['parent']] = true;
            }
        }

        // 付け替え先: 落とす区間の id → 親の id
        $redirect = [];

        for ($i = count($spans) - 1; $i >= 0 && count($redirect) < $limit; $i--) {
            $span = $spans[$i];

            if (isset($parents[$span['id']]) || ! $match($span)) {
                continue;
            }

            $redirect[$span['id']] = $span['parent'];
        }

        if ($redirect === []) {
            return $trace;
        }

        $trace['spans'] = array_values(array_filter($spans, static fn (array $span): bool => ! array_key_exists($span['id'], $redirect)));
        $trace['spans_truncated'] = true;

        if (is_array($trace['calls'] ?? null)) {
            foreach ($trace['calls'] as $i => $call) {
                if (is_array($call) && isset($call['span']) && array_key_exists($call['span'], $redirect)) {
                    $trace['calls'][$i]['span'] = $redirect[$call['span']];
                }
            }
        }

        return $trace;
    }

    /**
     * @param  array<string, mixed>  $trace
     */
    private function json(array $trace): string
    {
        return json_encode($trace, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';
    }
}
