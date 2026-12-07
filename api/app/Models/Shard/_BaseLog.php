<?php

namespace App\Models\Shard;

use App\Persistence\ApiSession;
use Nexus\Core\Models\Shard\_BaseLog as PersistenceBaseLog;
use Nexus\Core\Pitr\Logger\ShardMapper;
use NexusTidb\Traits\UuidPrimaryKey;

/**
 * _BaseLog
 *
 * log_* テーブルのモデル基底クラス（プレイヤーと同じシャードに書く）
 * Unit of Workパターンで管理されるログデータ
 */
abstract class _BaseLog extends PersistenceBaseLog implements _BaseLogInterface
{
    // TiDB利用時のみ、単一主キーidをUUIDで払い出す
    use UuidPrimaryKey;

    /**
     * ログイン中プレイヤーの割り当てシャードの接続を返す
     *
     * ログはプレイヤーと同じシャードへ書く（shard2 → shard2）
     */
    protected static function resolveShardConnection(): ?string
    {
        if (! ApiSession::hasSysPlayerId()) {
            return null;
        }

        return ShardMapper::resolveLogConnection(ApiSession::resolveConnectionName('shard'));
    }
}
