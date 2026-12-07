<?php

namespace Database\Seeders\Recording\Scenarios;

use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;

/**
 * RecordingNotificationManySeeder
 *
 * 目的: 通知一覧の 100 件の上限と「古い通知は出ない」の確認用に、未読の通知を 105 件入れる
 * （unread_count は 105、list は 100 件）。設計: docs/design/notification/db.md 8 節。
 *
 * 受け手・マーカー・冪等は RecordingNotificationSeeder と同じ（RECORDING_PLAYER_MY_ID で指した 1 人。
 * title が `[REC]` で始まる行を (sys_player_id, title) で updateOrInsert。RecordingResetSeeder が消す）。
 * 一覧に出るのは新しい 100 件（連番 006〜105）で、001〜005 は出ない。
 * 既定のシナリオ（make seed-recording）には入れない。RecordingNotificationSeeder と同じ人に流すと、
 * 両方の行が残る（未読は 105 + 3 件になる）。確認前に seed-recording-reset で戻すこと。
 */
class RecordingNotificationManySeeder extends RecordingNotificationSeeder
{
    /** 入れる件数（LIST_LIMIT の 100 を超える） */
    private const COUNT = 105;

    protected function apply(): void
    {
        $playerId = $this->resolvePlayerId();
        if ($playerId === null) {
            return;
        }

        $connection = $this->shardConnection($playerId);
        $now = ClockUtility::now();
        $nowString = $now->format('Y-m-d H:i:s');

        for ($i = 1; $i <= self::COUNT; $i++) {
            $number = sprintf('%03d', $i);

            DB::connection($connection)->table('trx_notification')->updateOrInsert(
                ['sys_player_id' => $playerId, 'title' => self::TITLE_PREFIX." 大量の通知 {$number}"],
                [
                    'type' => 'friend_apply_received',
                    'body' => "{$number} 番目の通知です（100 件の上限の確認用）。",
                    'payload' => json_encode(['sys_friend_apply_id' => 8000 + $i]),
                    'is_read' => false,
                    'read_at' => null,
                    'created_at' => $now->subMinutes(self::COUNT - $i)->format('Y-m-d H:i:s'),
                    'updated_at' => $nowString,
                ],
            );
        }

        $this->report('プレイヤーの通知に未読 '.self::COUNT.' 件を入れました（一覧に出るのは新しい 100 件）。');
    }
}
