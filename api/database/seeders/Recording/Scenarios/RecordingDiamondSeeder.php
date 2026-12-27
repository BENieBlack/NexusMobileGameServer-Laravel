<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;
use Illuminate\Support\Facades\DB;

/**
 * RecordingDiamondSeeder
 *
 * 動画撮影のプレイヤーに、ガチャを引けるだけの有償ダイヤを入れる（通常ガチャ rec_gacha_normal は
 * 有償ダイヤ 1 回 300・10 連 3000）。無償ダイヤ（trx_item の free_diamond）は触らない。
 *
 * 対象: 全シャードの trx_diamond に既にある行（プレイヤー × platform）。行が無いプレイヤーには作らない。
 * - trx_diamond.paid_amount: 有償ダイヤの残高（読み書きの正）。PAID_AMOUNT にする
 * - trx_diamond_balance: 購入単位の残高（消費は FIFO でここからも引く。合計が paid_amount に満たないと
 *   消費が例外になる）。billing_platform = BILLING_PLATFORM の行を 1 行持ち、その current_amount を
 *   「PAID_AMOUNT − 他の行の残高の合計（下限 0）」にそろえる。他の行は変えない
 *
 * 冪等: 何度流しても同じ値。環境ガードは基底クラス。
 */
class RecordingDiamondSeeder extends RecordingScenarioSeeder
{
    /** 入れる有償ダイヤ */
    public const PAID_AMOUNT = 5000;

    /** 録画用の残高の行を表す billing_platform */
    public const BILLING_PLATFORM = 'Recording';

    protected function apply(): void
    {
        $updated = 0;
        foreach ($this->shardConnections() as $connection) {
            $db = DB::connection($connection);
            $rows = $db->table('trx_diamond')->where('is_delete', false)->get(['sys_player_id', 'platform']);
            foreach ($rows as $row) {
                $this->applyRow($connection, (int) $row->sys_player_id, (string) $row->platform);
                $updated++;
            }
        }

        $this->command?->info("[REC] 有償ダイヤ（trx_diamond.paid_amount）を {$updated} 行、".self::PAID_AMOUNT.' にそろえました。');
    }

    /** 1 行（プレイヤー × platform）を更新する */
    private function applyRow(string $connection, int $playerId, string $platform): void
    {
        $db = DB::connection($connection);
        $now = now()->toDateTimeString();

        $others = (int) $db->table('trx_diamond_balance')
            ->where('sys_player_id', $playerId)->where('platform', $platform)
            ->where('is_delete', false)->where('billing_platform', '!=', self::BILLING_PLATFORM)
            ->sum('current_amount');
        $mine = max(0, self::PAID_AMOUNT - $others);

        $key = ['sys_player_id' => $playerId, 'platform' => $platform, 'billing_platform' => self::BILLING_PLATFORM];
        $existing = $db->table('trx_diamond_balance')->where($key)->exists();
        if ($existing) {
            $db->table('trx_diamond_balance')->where($key)->update([
                'current_amount' => $mine,
                'purchase_amount' => $mine,
                'is_delete' => false,
                'updated_at' => $now,
            ]);
        } else {
            $db->table('trx_diamond_balance')->insert($key + [
                'current_amount' => $mine,
                'purchase_amount' => $mine,
                'unit_price' => 0,
                'is_delete' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $db->table('trx_diamond')->where('sys_player_id', $playerId)->where('platform', $platform)
            ->update(['paid_amount' => $others + $mine, 'updated_at' => $now]);
    }

    /**
     * @return list<string>
     */
    private function shardConnections(): array
    {
        /** @var list<string> */
        return config('database.pitr.active_shard_connections', []);
    }
}
