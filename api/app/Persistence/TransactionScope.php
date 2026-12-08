<?php

namespace App\Persistence;

/**
 * TransactionScope
 *
 * 書き込みトランザクションの BEGIN の対象（`config('database.pitr.transaction_scope')`）
 *
 * 設計: docs/design/write-transaction-shard-narrowing.md の 7.1。
 * - All: 全 shard（既定・従来どおり）
 * - Detect: BEGIN は全 shard のまま。絞っていたら対象外になる書き込みを Log::warning に記録するだけ
 * - Narrow: system ＋ 自分の shard ＋ #[TransactionConnections] の宣言だけ BEGIN する。宣言外の書き込みは
 *   非本番で LogicException、本番で Log::error ＋ その接続で BEGIN を足して続行（TiDB のときは All と同じ動き）
 */
enum TransactionScope: string
{
    case All = 'all';
    case Detect = 'detect';
    case Narrow = 'narrow';

    /**
     * 設定から読む。未設定・不正な値は All（従来の挙動）として扱う
     */
    public static function fromConfig(): self
    {
        $value = config('database.pitr.transaction_scope', 'all');

        return is_string($value) ? (self::tryFrom($value) ?? self::All) : self::All;
    }
}
