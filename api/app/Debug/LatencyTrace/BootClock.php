<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

/**
 * 「boot まで」の終わり（`$app->booted()` の時刻）だけを覚える。
 * ヘッダーの無い通常リクエストでも毎回呼ばれるので、記録クラスを作らず時刻を 1 つ持つだけにする。
 */
final class BootClock
{
    private static ?float $bootedAt = null;

    public static function mark(): void
    {
        self::$bootedAt = microtime(true);
    }

    public static function bootedAt(): ?float
    {
        return self::$bootedAt;
    }
}
