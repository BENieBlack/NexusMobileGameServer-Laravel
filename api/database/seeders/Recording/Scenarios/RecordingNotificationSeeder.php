<?php

namespace Database\Seeders\Recording\Scenarios;

use Database\Seeders\Recording\RecordingScenarioSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;

/**
 * RecordingNotificationSeeder
 *
 * 目的: 通知（notification）のクライアントの動作確認・動画撮影のために、通知を用意する。
 * 設計: docs/design/notification/db.md 8 節（全体設計は Nexus の docs/design/notification/overview.md）。
 *
 * ## 入るもの
 * 環境変数 RECORDING_PLAYER_MY_ID で指した 1 人のプレイヤーのシャードの trx_notification。
 * RECORDING_PLAYER_MY_ID が無い・該当プレイヤーがいないときは何も書かず、警告を出す。
 * - 未読 3 件・既読 2 件（個人宛の 5 種を 1 件ずつ。payload は許可リストの形）
 * - 長い本文 1 件（既読。改行・折り返しの確認用。種別は guild_apply_received）
 * 未知の種別の行は入れない（現行は list が 500 になるため）。
 *
 * ## 冪等のマーカー
 * trx_notification.id は AUTO_INCREMENT なので、(sys_player_id, title) で updateOrInsert する。
 * title が `[REC]` で始まる行が目印で、RecordingResetSeeder がその行を全シャードから消す。
 * 流し直すと、既読の状態と日時を初期値に戻す（日時は流した時刻からの相対）。
 *
 * 副作用: 既存プレイヤーの trx_notification に行を足す（マーカーの行だけ。他の行は触らない）。
 * ホームの未読バッジなどに影響するため、既定のシナリオ（make seed-recording）には入れない。
 */
class RecordingNotificationSeeder extends RecordingScenarioSeeder
{
    /** 録画用の通知（trx_notification.title）の接頭辞 */
    public const TITLE_PREFIX = '[REC]';

    /** 対象のプレイヤー（sys_player.my_id）を指す環境変数（RecordingMailboxSeeder と同じ） */
    public const ENV_PLAYER_MY_ID = 'RECORDING_PLAYER_MY_ID';

    /**
     * 録画用の通知。古い順に並べる（id の昇順＝作成順。一覧は新しい順に出る）。
     *
     * @var list<array{type: string, title: string, body: string, payload: array<string, int>, is_read: bool}>
     */
    private const NOTIFICATIONS = [
        [
            'type' => 'guild_apply_rejected', 'title' => '[REC] ギルドへの加入申請が却下されました',
            'body' => 'ギルドへの加入申請が却下されました。', 'payload' => ['sys_guild_apply_id' => 9001, 'sys_guild_id' => 9001],
            'is_read' => true,
        ],
        [
            'type' => 'guild_apply_accepted', 'title' => '[REC] ギルドへの加入申請が承認されました',
            'body' => 'ギルドへの加入申請が承認されました。', 'payload' => ['sys_guild_apply_id' => 9002, 'sys_guild_id' => 9001],
            'is_read' => true,
        ],
        [
            'type' => 'guild_apply_received', 'title' => '[REC] ギルドへの加入申請が届きました（長い本文）',
            'body' => "ギルドへの加入申請が届きました。申請一覧から承認または却下できます。\n"
                .'本文が長いときの折り返しと改行の表示を確かめるための通知です。'
                .'この文章は、画面の幅に収まらない長さになるよう、意図的に繰り返しています。'
                .'この文章は、画面の幅に収まらない長さになるよう、意図的に繰り返しています。'."\n"
                .'3 行目です。末尾まで表示できていることを確認してください。',
            'payload' => ['sys_guild_apply_id' => 9003, 'sys_guild_id' => 9001],
            'is_read' => true,
        ],
        [
            'type' => 'friend_apply_accepted', 'title' => '[REC] フレンド申請が承認されました',
            'body' => 'フレンド申請が承認されました。', 'payload' => ['sys_friend_apply_id' => 9001],
            'is_read' => false,
        ],
        [
            'type' => 'guild_apply_received', 'title' => '[REC] ギルドへの加入申請が届きました',
            'body' => 'ギルドへの加入申請が届きました。申請一覧から承認できます。',
            'payload' => ['sys_guild_apply_id' => 9004, 'sys_guild_id' => 9001],
            'is_read' => false,
        ],
        [
            'type' => 'friend_apply_received', 'title' => '[REC] フレンド申請が届きました',
            'body' => 'フレンド申請が届きました。申請一覧から承認できます。', 'payload' => ['sys_friend_apply_id' => 9002],
            'is_read' => false,
        ],
    ];

    protected function apply(): void
    {
        $playerId = $this->resolvePlayerId();
        if ($playerId === null) {
            return;
        }

        $connection = $this->trxConnection($playerId);
        $now = ClockUtility::now();
        $nowString = $now->format('Y-m-d H:i:s');
        $count = count(self::NOTIFICATIONS);

        foreach (self::NOTIFICATIONS as $index => $notification) {
            // 古いものほど過去（1 件あたり 1 分）
            $createdAt = $now->subMinutes($count - $index)->format('Y-m-d H:i:s');

            DB::connection($connection)->table('trx_notification')->updateOrInsert(
                ['sys_player_id' => $playerId, 'title' => $notification['title']],
                [
                    'type' => $notification['type'],
                    'body' => $notification['body'],
                    'payload' => json_encode($notification['payload']),
                    'is_read' => $notification['is_read'],
                    'read_at' => $notification['is_read'] ? $nowString : null,
                    'created_at' => $createdAt,
                    'updated_at' => $nowString,
                ],
            );
        }

        $this->report("プレイヤーの通知に {$count} 件（未読 3・既読 3。長い本文 1 件を含む）を入れました。");
    }

    /**
     * 対象のプレイヤーの sys_player.id。指定が無い・いないときは警告を出して null
     */
    protected function resolvePlayerId(): ?int
    {
        $value = getenv(self::ENV_PLAYER_MY_ID);
        $myId = $value === false || trim($value) === '' ? null : trim($value);
        if ($myId === null) {
            $this->warn(self::ENV_PLAYER_MY_ID.' が無いので、通知（trx_notification）は書きません（対象のプレイヤーの my_id を指定してください）。');

            return null;
        }

        $player = DB::connection('system')->table('sys_player')->where('my_id', $myId)->first();
        if ($player === null) {
            $this->warn("my_id = {$myId} のプレイヤーがいないので、通知は書きません。");

            return null;
        }

        return (int) $player->id;
    }

    protected function warn(string $message): void
    {
        $this->command?->warn('[REC] '.$message);
    }

    /** プレイヤーの割り当て先の trx シャードの接続名 */
    protected function trxConnection(int $playerId): string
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
