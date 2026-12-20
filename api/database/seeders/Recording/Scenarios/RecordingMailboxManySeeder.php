<?php

namespace Database\Seeders\Recording\Scenarios;

use App\Models\Master\MstMailboxContent;
use Database\Seeders\Recording\RecordingScenarioSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Models\Master\_BaseMst;
use Nexus\Core\Utilities\ClockUtility;

/**
 * RecordingMailboxManySeeder
 *
 * 目的: メールボックスの一覧が件数の多いとき（数十通）の重さを見るために、メールを多く用意する。
 * 検査項目: DEVICE_CHECKS の M4（件数が多いときの重さ）。RecordingMailboxSeeder の仕組みを、件数だけ増やした版。
 *
 * ## 入るもの
 * - mst（`mst` 接続の既定 DB。基底 DB）: mst_message・mst_message__l10n（ja）・mst_mailbox・mst_mailbox_content。
 *   id は接頭辞 `rec_mail_`（RecordingMailboxSeeder::ID_PREFIX）の続きの `rec_mail_many_001` から `rec_mail_many_060`。
 * - trx（環境変数 RECORDING_PLAYER_MY_ID で指した 1 人のプレイヤーのシャードの trx_mailbox）。
 *   奇数番は未読、偶数番は既読。添付は 100 ゴールドの 1 種類。期限は流した時刻から 30 日。
 *   RECORDING_PLAYER_MY_ID が無い・該当プレイヤーがいないときは、mst だけ入れて trx は書かず、警告を出す。
 *
 * ## 冪等のマーカーと削除
 * 接頭辞 `rec_mail_` が目印なので、RecordingResetSeeder と RecordingMailboxResetSeeder の削除（接頭辞の行）の対象になる。
 * 流し直すと、状態（既読・期限）を初期値に戻す（mst_mailbox_id と sys_player_id で updateOrInsert）。
 *
 * ## 版の DB（注意）
 * RecordingMailboxSeeder と同じ。基底 DB に入れた行は、build した版の DB には入らない。
 *
 * 副作用: 既存プレイヤーの trx_mailbox に行を足す（接頭辞の行だけ。他の行は触らない）。
 * 既定のシナリオ（make seed-recording）には入れない（既存プレイヤーに書くため）。
 *
 * 前提: make seed 済み（mst_item の gold。RecordingMailboxSeeder の前提と同じ）。
 */
class RecordingMailboxManySeeder extends RecordingScenarioSeeder
{
    /** 録画用のメールの件数 */
    public const COUNT = 60;

    /** 対象のプレイヤー（sys_player.my_id）を指す環境変数（RecordingMailboxSeeder と同じ） */
    public const ENV_PLAYER_MY_ID = RecordingMailboxSeeder::ENV_PLAYER_MY_ID;

    protected function apply(): void
    {
        _BaseMst::allowWrites(function (): void {
            $this->upsertMaster();
        });
        $this->report('メールのマスター（'.self::COUNT.' 通）を入れました。');

        $myId = $this->env(self::ENV_PLAYER_MY_ID);
        if ($myId === null) {
            $this->warn(self::ENV_PLAYER_MY_ID.' が無いので、受信箱（trx_mailbox）は書きません（対象のプレイヤーの my_id を指定してください）。');

            return;
        }
        $player = DB::connection('system')->table('sys_player')->where('my_id', $myId)->first();
        if ($player === null) {
            $this->warn("my_id = {$myId} のプレイヤーがいないので、受信箱は書きません。");

            return;
        }

        $this->upsertInbox((int) $player->id);
        $this->report("プレイヤー {$myId} の受信箱に ".self::COUNT.' 通を入れました。');
    }

    /** 連番の録画用メールの id（接頭辞の続きの 3 桁） */
    public static function mailId(int $number): string
    {
        return RecordingMailboxSeeder::ID_PREFIX.sprintf('many_%03d', $number);
    }

    /** 奇数番は未読、偶数番は既読 */
    public static function isOpened(int $number): bool
    {
        return $number % 2 === 0;
    }

    private function upsertMaster(): void
    {
        $now = ClockUtility::nowToString();
        $mst = DB::connection('master');

        for ($number = 1; $number <= self::COUNT; $number++) {
            $id = self::mailId($number);
            $title = sprintf('【録画用】大量のメール %03d', $number);

            $mst->table('mst_message')->updateOrInsert(['id' => $id], ['updated_at' => $now]);
            $mst->table('mst_message__l10n')->updateOrInsert(
                ['mst_message_id' => $id, 'language' => 'ja'],
                ['title' => $title, 'body' => "{$number} 番目のメールです（件数の確認用）。", 'updated_at' => $now],
            );
            $mst->table('mst_mailbox')->updateOrInsert(
                ['id' => $id],
                [
                    'mst_message_id' => $id,
                    'category' => 'system',
                    'priority' => 'normal',
                    'sender_type' => 'system',
                    'sender_id' => null,
                    'expires_in_days' => 30,
                    'is_bulk_distributable' => false,
                    'updated_at' => $now,
                ],
            );
            $mst->table('mst_mailbox_content')->updateOrInsert(
                ['id' => MstMailboxContent::makeId($id, 'gold', 'gold')],
                [
                    'mst_mailbox_id' => $id,
                    'content_type' => 'gold',
                    'content_mst_id' => 'gold',
                    'content_option' => null,
                    'content_quantity' => 1,
                    'amount' => 100,
                    'is_highlight' => false,
                    'sort_desc' => 1,
                    'updated_at' => $now,
                ],
            );
        }
    }

    private function upsertInbox(int $playerId): void
    {
        $connection = $this->shardConnection($playerId);
        $now = ClockUtility::now();
        $nowString = $now->format('Y-m-d H:i:s');
        $expiresAt = $now->addDays(30)->format('Y-m-d H:i:s');

        for ($number = 1; $number <= self::COUNT; $number++) {
            $isOpened = self::isOpened($number);

            DB::connection($connection)->table('trx_mailbox')->updateOrInsert(
                ['sys_player_id' => $playerId, 'mst_mailbox_id' => self::mailId($number)],
                [
                    'is_opened' => $isOpened,
                    'is_received' => false,
                    'is_protected' => false,
                    'is_delete' => false,
                    'expires_at' => $expiresAt,
                    'read_at' => $isOpened ? $nowString : null,
                    'received_at' => null,
                    'sender_name' => null,
                    'custom_params' => null,
                    'updated_at' => $nowString,
                ],
            );
        }
    }

    /** 環境変数を読む。未設定・空文字は null */
    private function env(string $name): ?string
    {
        $value = getenv($name);

        return $value === false || trim($value) === '' ? null : trim($value);
    }

    private function warn(string $message): void
    {
        $this->command?->warn('[REC] '.$message);
    }

    /** プレイヤーの割り当て先のシャードの接続名 */
    private function shardConnection(int $playerId): string
    {
        $nodeNo = DB::connection('system')->table('sys_sharding_node_player as p')
            ->join('sys_sharding_node as n', 'n.id', '=', 'p.sys_sharding_node_id')
            ->where('p.sys_player_id', $playerId)
            ->value('n.node_no');

        if ($nodeNo === null) {
            throw new \RuntimeException("プレイヤー {$playerId} のシャード割り当てがありません（sign_up 済みのプレイヤーを指定してください）");
        }

        return 'shard'.$nodeNo;
    }
}
