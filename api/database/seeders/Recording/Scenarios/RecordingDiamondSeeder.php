<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;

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
 *   「PAID_AMOUNT − 他の行の残高の合計」にそろえる。他の行は変えない
 *
 * 事前検査: 書き込みの前に全対象行を調べ、他の行の残高の合計が PAID_AMOUNT を超える行が 1 行でもあれば、
 * 何も書かずに RuntimeException で止める（合計を PAID_AMOUNT にそろえられないため）。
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
        // 事前検査: 対象の全行（全シャード・全プレイヤー・全プラットフォーム）の他の残高の合計を先に求める
        $targets = [];
        $over = 0;
        foreach ($this->shardConnections() as $connection) {
            $db = DB::connection($connection);
            $rows = $db->table('trx_diamond')->where('is_delete', false)->get(['sys_player_id', 'platform']);
            foreach ($rows as $row) {
                $playerId = (int) $row->sys_player_id;
                $platform = (string) $row->platform;
                $others = $this->othersTotal($connection, $playerId, $platform);
                if ($others > static::PAID_AMOUNT) {
                    $over++;
                }
                $targets[] = [$connection, $playerId, $platform, $others];
            }
        }
        if ($over > 0) {
            throw new \RuntimeException('他の残高の合計が '.static::PAID_AMOUNT." を超える行が {$over} 件あるため、何も書かずに止めました。");
        }

        // 検査の後にだけ書き込む
        foreach ($targets as [$connection, $playerId, $platform, $others]) {
            $this->applyRow($connection, $playerId, $platform, $others);
        }

        $this->command?->info('[REC] 有償ダイヤ（trx_diamond.paid_amount）を '.count($targets).' 行、'.static::PAID_AMOUNT.' にそろえました。');
    }

    /** 録画用以外の残高（未削除）の合計 */
    private function othersTotal(string $connection, int $playerId, string $platform): int
    {
        return (int) DB::connection($connection)->table('trx_diamond_balance')
            ->where('sys_player_id', $playerId)->where('platform', $platform)
            ->where('is_delete', false)->where('billing_platform', '!=', self::BILLING_PLATFORM)
            ->sum('current_amount');
    }

    /** 1 行（プレイヤー × platform）を更新する。$others は事前検査済み（PAID_AMOUNT 以下） */
    private function applyRow(string $connection, int $playerId, string $platform, int $others): void
    {
        $db = DB::connection($connection);
        $now = ClockUtility::nowToString();

        $mine = static::PAID_AMOUNT - $others;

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
