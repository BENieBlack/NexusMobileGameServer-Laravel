<?php

namespace Database\Seeders\Concerns;

/**
 * UsesShardConnections
 *
 * Trx / Log 系のシーダーが、全シャードの接続名（shard1, shard2, ...）を得るための共通処理。
 *
 * 接続名の一覧は config('database.pitr.active_shard_connections') から取る。これは DB_SHARD_COUNT から
 * 作られ、ShardAssignmentService（プレイヤーの割り当て先の候補）も同じ設定を見ている。
 * シーダーが接続名を ['shard1', 'shard2'] とハードコードすると、DB_SHARD_COUNT=3 の環境で
 * shard3 に割り当てられたプレイヤーが対象外になるため、必ずこの一覧を使う。
 */
trait UsesShardConnections
{
    /**
     * 全シャードの接続名を返す。
     *
     * @return list<string> 例: ['shard1', 'shard2', 'shard3']。設定が無ければ shard1 だけ
     */
    protected function shardConnections(): array
    {
        /** @var list<string> $connections */
        $connections = config('database.pitr.active_shard_connections', ['shard1']);

        return array_values($connections);
    }
}
