<?php

namespace Database\Seeders\Recording\Scenarios;

use App\Models\Master\MstMailboxContent;
use Database\Seeders\Recording\RecordingScenarioSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Models\Master\_BaseMst;
use Nexus\Core\Utilities\ClockUtility;

/**
 * RecordingMailboxSeeder
 *
 * 目的: メールボックス（mailbox）のクライアントの動作確認・動画撮影のために、メールを用意する。
 * メールを作る処理が本体に無いので、このシーダーで作る。設計: docs/design/mailbox/db.md 7 節
 * （全体設計は Nexus の docs/design/mailbox/overview.md 6 節）。
 *
 * ## 入るもの
 * - mst（`mst` 接続の既定 DB。artisan では基底 DB。下の「版の DB」を参照）: mst_message・mst_message__l10n（ja）・mst_mailbox・mst_mailbox_content。
 *   id は接頭辞 `rec_mail_`（ID_PREFIX）。mst_mailbox_content.id は MstMailboxContent::makeId。
 *   custom_params を使うテンプレート（{player.name} など）は入れない
 * - trx（環境変数 RECORDING_PLAYER_MY_ID で指した 1 人のプレイヤーのシャードの trx_mailbox）。
 *   RECORDING_PLAYER_MY_ID が無い・該当プレイヤーがいないときは、mst だけ入れて trx は書かず、警告を出す
 *
 * ## 受信箱の種類（MAILS。1 種類 1 通）
 * 未読・既読・受け取り済み・ロック済み・期限が近い（数分後）・期限切れ（expires_at が過去で is_delete = 0。
 * バッチ前の状態）・論理削除済み（is_delete = 1）・無期限（expires_at NULL・添付なし）・
 * content_quantity が 1 以外（一覧の数量と付与量の食い違い D1 の確認用）。
 *
 * ## 冪等のマーカー
 * trx_mailbox.id は AUTO_INCREMENT なので、(sys_player_id, mst_mailbox_id) で updateOrInsert する
 * （1 人・1 つの録画用メールにつき 1 行）。mst_mailbox_id の接頭辞 `rec_mail_` が目印で、
 * RecordingResetSeeder がその接頭辞の行を（mst と全シャードの trx から）消す。
 * 流し直すと、状態（既読・受け取り済み・期限）を初期値に戻す（期限は流した時刻からの相対）。
 *
 * ## 版の DB（注意）
 * 基底 DB に入れた行は、build した版の DB には入らない（tool の MasterVersionDatabase::createFromBase は表定義だけを複製し、
 * 行は loadFolded が build の折り畳み結果＝シートの採用行から入れる）。API はリクエストごとにいまの版の mst DB を読むので、
 * API から見えるのは、いまの版が基底 DB のときだけ（いまの開発 DB は最新の版が基底 DB を指す）。
 * いまの版が別の DB のときは、その版の mst DB へ別途入れる必要がある（このシーダーはやらない）。
 *
 * 副作用: 既存プレイヤーの trx_mailbox に行を足す（接頭辞の行だけ。他の行は触らない）。
 * 受け取りで付与されたもの（trx_wallet など）は Reset では戻らない。マスターの変更なので、
 * 配信済みの版の配信ファイルには反映されない。
 * 既定のシナリオ（make seed-recording）には入れない（既存プレイヤーに書くため）。
 *
 * 前提: make seed 済み（mst_item の free_diamond・stamina_50）。
 */
class RecordingMailboxSeeder extends RecordingScenarioSeeder
{
    /** 録画用のメール（mst_message / mst_mailbox / trx_mailbox.mst_mailbox_id）の id の接頭辞 */
    public const ID_PREFIX = 'rec_mail_';

    /** 対象のプレイヤー（sys_player.my_id）を指す環境変数（RecordingLoginBonusProgressSeeder と同じ） */
    public const ENV_PLAYER_MY_ID = 'RECORDING_PLAYER_MY_ID';

    /** 期限が近いメールの残り時間（分） */
    private const EXPIRING_MINUTES = 5;

    /**
     * 録画用のメール。キーは接頭辞を除いた名前。
     *
     * state: unread / opened / received / locked / expiring / expired / deleted / no_expiry
     * contents: [[content_type, content_mst_id, content_quantity, amount], ...]（付与量 = content_quantity × amount）
     *
     * @var array<string, array{category: string, priority: string, title: string, body: string, state: string, contents: list<array{0: string, 1: string, 2: int, 3: int}>}>
     */
    private const MAILS = [
        'unread' => [
            'category' => 'system', 'priority' => 'normal',
            'title' => '【録画用】未読のお知らせ', 'body' => '未読のメールです。ゴールドが添付されています。',
            'state' => 'unread', 'contents' => [['gold', 'gold', 1, 1000]],
        ],
        'opened' => [
            'category' => 'system', 'priority' => 'important',
            'title' => '【録画用】既読のお知らせ', 'body' => '既読のメールです。無償ダイヤが添付されています。',
            'state' => 'opened', 'contents' => [['item', 'free_diamond', 1, 100]],
        ],
        'received' => [
            'category' => 'reward', 'priority' => 'normal',
            'title' => '【録画用】受け取り済みの報酬', 'body' => '添付を受け取り済みのメールです。',
            'state' => 'received', 'contents' => [['item', 'stamina_50', 1, 1]],
        ],
        'locked' => [
            'category' => 'system', 'priority' => 'urgent',
            'title' => '【録画用】ロック済みの重要なお知らせ', 'body' => 'ロック（保護）されたメールです。',
            'state' => 'locked', 'contents' => [['gold', 'gold', 1, 5000]],
        ],
        'expiring' => [
            'category' => 'reward', 'priority' => 'important',
            'title' => '【録画用】まもなく期限切れ', 'body' => '期限が数分後のメールです。',
            'state' => 'expiring', 'contents' => [['gold', 'gold', 1, 300]],
        ],
        'expired' => [
            'category' => 'system', 'priority' => 'normal',
            'title' => '【録画用】期限切れ（バッチ前）', 'body' => '期限が過ぎていますが、まだ論理削除されていないメールです。一覧には出ません。',
            'state' => 'expired', 'contents' => [['gold', 'gold', 1, 200]],
        ],
        'deleted' => [
            'category' => 'system', 'priority' => 'normal',
            'title' => '【録画用】論理削除済み', 'body' => '論理削除済みのメールです。一覧には出ません。',
            'state' => 'deleted', 'contents' => [['gold', 'gold', 1, 200]],
        ],
        'no_expiry' => [
            'category' => 'friend', 'priority' => 'normal',
            'title' => '【録画用】無期限・添付なし', 'body' => '期限がなく、添付もないメールです。',
            'state' => 'no_expiry', 'contents' => [],
        ],
        'multi_quantity' => [
            'category' => 'reward', 'priority' => 'important',
            'title' => '【録画用】数量が 1 でない添付', 'body' => 'ゴールド（1 配布あたり 10 × 3 回 = 30）とスタミナ（1 配布あたり 5 × 2 回 = 10）の添付です。',
            'state' => 'unread', 'contents' => [['gold', 'gold', 10, 3], ['stamina', 'stamina', 5, 2]],
        ],
    ];

    protected function apply(): void
    {
        _BaseMst::allowWrites(function (): void {
            $this->upsertMaster();
        });
        $this->report('メールのマスター（'.count(self::MAILS).' 通）を入れました。');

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
        $this->report("プレイヤー {$myId} の受信箱に ".count(self::MAILS).' 通を入れました。');
    }

    private function upsertMaster(): void
    {
        $now = ClockUtility::nowToString();
        $mst = DB::connection('master');

        foreach (self::MAILS as $key => $mail) {
            $id = self::ID_PREFIX.$key;

            $mst->table('mst_message')->updateOrInsert(['id' => $id], ['updated_at' => $now]);
            $mst->table('mst_message__l10n')->updateOrInsert(
                ['mst_message_id' => $id, 'language' => 'ja'],
                ['title' => $mail['title'], 'body' => $mail['body'], 'updated_at' => $now],
            );
            $mst->table('mst_mailbox')->updateOrInsert(
                ['id' => $id],
                [
                    'mst_message_id' => $id,
                    'category' => $mail['category'],
                    'priority' => $mail['priority'],
                    'sender_type' => 'system',
                    'sender_id' => null,
                    'expires_in_days' => $mail['state'] === 'no_expiry' ? 0 : 30,
                    'is_bulk_distributable' => false,
                    'updated_at' => $now,
                ],
            );

            foreach ($mail['contents'] as $sort => [$type, $mstId, $quantity, $amount]) {
                $mst->table('mst_mailbox_content')->updateOrInsert(
                    ['id' => MstMailboxContent::makeId($id, $type, $mstId)],
                    [
                        'mst_mailbox_id' => $id,
                        'content_type' => $type,
                        'content_mst_id' => $mstId,
                        'content_option' => null,
                        'content_quantity' => $quantity,
                        'amount' => $amount,
                        'is_highlight' => false,
                        'sort_desc' => count($mail['contents']) - $sort,
                        'updated_at' => $now,
                    ],
                );
            }
        }
    }

    private function upsertInbox(int $playerId): void
    {
        $connection = $this->shardConnection($playerId);
        $now = ClockUtility::now();
        $nowString = $now->format('Y-m-d H:i:s');

        foreach (self::MAILS as $key => $mail) {
            $state = $mail['state'];

            $expiresAt = match ($state) {
                'no_expiry' => null,
                'expiring' => $now->addMinutes(self::EXPIRING_MINUTES)->format('Y-m-d H:i:s'),
                'expired' => $now->subDay()->format('Y-m-d H:i:s'),
                default => $now->addDays(30)->format('Y-m-d H:i:s'),
            };
            $isOpened = in_array($state, ['opened', 'received', 'locked', 'deleted'], true);

            DB::connection($connection)->table('trx_mailbox')->updateOrInsert(
                ['sys_player_id' => $playerId, 'mst_mailbox_id' => self::ID_PREFIX.$key],
                [
                    'is_opened' => $isOpened,
                    'is_received' => $state === 'received',
                    'is_protected' => $state === 'locked',
                    'is_delete' => $state === 'deleted',
                    'expires_at' => $expiresAt,
                    'read_at' => $isOpened ? $nowString : null,
                    'received_at' => $state === 'received' ? $nowString : null,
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
