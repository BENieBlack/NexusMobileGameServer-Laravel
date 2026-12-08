<?php

namespace App\Domain;

use Attribute;

/**
 * TransactionConnections
 *
 * UseCase が、書き込みトランザクションの既定の対象（system と自分の shard）に加えて書く接続の宣言
 *
 * 設計: docs/design/write-transaction-shard-narrowing.md の 4.2（名前は仮置き）。
 * 他プレイヤーの shard へ同期的に書く必要が新しくできたときだけ付ける（最後の手段。まずは設計変更として扱う）。
 * 通知ジョブ（afterCommit）は別トランザクションなので宣言は要らない。
 * いまは `transaction_scope=detect` の監査（絞っていたら宣言外になる書き込みの警告）でだけ読まれる。
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class TransactionConnections
{
    /**
     * @var array<int, string>
     */
    public readonly array $connections;

    public function __construct(string ...$connections)
    {
        $this->connections = array_values($connections);
    }
}
