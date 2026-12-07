<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

use Illuminate\Contracts\Redis\Factory as RedisFactory;

/**
 * トレースを Redis に短時間置く（キー `latency-trace:{id}`、TTL 120 秒、1 件 256 KB まで）。
 *
 * 上限を超えるときは呼び出し（calls）を後ろから落として `truncated: true` にする。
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
     * 上限に収まる JSON にする。収まらないときは calls を後ろから落とす。
     *
     * @param  array<string, mixed>  $trace
     */
    public function encode(array $trace): string
    {
        $json = $this->json($trace);

        if (strlen($json) <= $this->maxBytes) {
            return $json;
        }

        $calls = is_array($trace['calls'] ?? null) ? array_values($trace['calls']) : [];
        $trace['truncated'] = true;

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

        return $json;
    }

    /**
     * @param  array<string, mixed>  $trace
     */
    private function json(array $trace): string
    {
        return json_encode($trace, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';
    }
}
