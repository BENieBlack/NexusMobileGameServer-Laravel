<?php

namespace App\Support;

/**
 * ログ（log_*）が入るシャード接続の名前を返す
 *
 * プレイヤーごとのデータは shard1〜shardN（N は DB_SHARD_COUNT）に分かれて入る。
 * ダッシュボードの集計は、1 つのシャードだけを読むと過小になるので、全シャードを回す。
 */
final class LogShardConnections
{
    /**
     * 全シャードの接続名（DB_SHARD_COUNT 分。config('database.shard_count')）
     *
     * @return list<string>
     */
    public static function names(): array
    {
        $count = max(1, (int) config('database.shard_count', 2));

        return array_map(static fn (int $i): string => "shard{$i}", range(1, $count));
    }
}
