<?php

namespace Nexus\Core\Pitr\Logger;

/**
 * ShardMapper
 *
 * シャード DB 接続と log_* の接続（同名の shardN）のマッピングを管理
 * 動的シャーディング対応（DB_SHARD_COUNT環境変数でシャード数を制御）
 */
class ShardMapper
{
    /**
     * シャード DB 接続名から対応するlog_* の接続名（shardN）を取得
     *
     * @param  string  $shardConnection
     * @return string
     *
     * @throws \InvalidArgumentException
     */
    public static function resolveLogConnection(string $shardConnection): string
    {
        // ログは対応するtrxシャードと同じDBへ保存する。
        if (preg_match('/^shard(\d+)$/', $shardConnection, $matches)) {
            $shardNumber = (int) $matches[1];
            $maxShards = self::getMaxShardCount();

            if ($shardNumber >= 1 && $shardNumber <= $maxShards) {
                return "shard{$shardNumber}";
            }
        }

        throw new \InvalidArgumentException("Unknown shard connection: {$shardConnection}");
    }

    /**
     * log_* の接続名（shardN）から対応するシャード DB 接続名を取得
     *
     * @param  string  $logConnection
     * @return string
     *
     * @throws \InvalidArgumentException
     */
    public static function resolveShardConnection(string $logConnection): string
    {
        // 動的シャーディング: shard1 -> shard1, shard2 -> shard2, ...
        if (preg_match('/^shard(\d+)$/', $logConnection, $matches)) {
            $shardNumber = (int) $matches[1];
            $maxShards = self::getMaxShardCount();

            if ($shardNumber >= 1 && $shardNumber <= $maxShards) {
                return "shard{$shardNumber}";
            }
        }

        throw new \InvalidArgumentException("Unknown log connection: {$logConnection}");
    }

    /**
     * すべてのlog_* の接続名（shardN）を取得
     *
     * @return array<string>
     */
    public static function allLogConnections(): array
    {
        $maxShards = self::getMaxShardCount();
        $connections = [];

        for ($i = 1; $i <= $maxShards; $i++) {
            $connections[] = "shard{$i}";
        }

        return $connections;
    }

    /**
     * すべてのシャード DB 接続名を取得
     *
     * @return array<string>
     */
    public static function allShardConnections(): array
    {
        $maxShards = self::getMaxShardCount();
        $connections = [];

        for ($i = 1; $i <= $maxShards; $i++) {
            $connections[] = "shard{$i}";
        }

        return $connections;
    }

    /**
     * 指定されたシャード DB 接続が有効かチェック
     *
     * @param  string  $shardConnection
     * @return bool
     */
    public static function isValidShardConnection(string $shardConnection): bool
    {
        // 動的シャーディング
        if (preg_match('/^shard(\d+)$/', $shardConnection, $matches)) {
            $shardNumber = (int) $matches[1];
            $maxShards = self::getMaxShardCount();

            return $shardNumber >= 1 && $shardNumber <= $maxShards;
        }

        return false;
    }

    /**
     * 指定された log_* の接続（shardN）が有効かチェック
     *
     * @param  string  $logConnection
     * @return bool
     */
    public static function isValidLogConnection(string $logConnection): bool
    {
        // 動的シャーディング
        if (preg_match('/^shard(\d+)$/', $logConnection, $matches)) {
            $shardNumber = (int) $matches[1];
            $maxShards = self::getMaxShardCount();

            return $shardNumber >= 1 && $shardNumber <= $maxShards;
        }

        return false;
    }

    /**
     * 最大シャード数を取得
     *
     * @return int
     */
    private static function getMaxShardCount(): int
    {
        return (int) (getenv('DB_SHARD_COUNT') ?: 2);
    }
}
