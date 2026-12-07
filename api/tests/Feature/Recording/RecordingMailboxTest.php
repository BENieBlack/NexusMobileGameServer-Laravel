<?php

namespace Tests\Feature\Recording;

use App\Persistence\ApiSession;
use Database\Seeders\Recording\RecordingScenarioSeeder;
use Database\Seeders\Recording\RecordingSeeder;
use Database\Seeders\Recording\Scenarios\RecordingMailboxSeeder;
use Database\Seeders\Recording\Scenarios\RecordingResetSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\UnitOfWork\Persistence\QueryManager;
use PHPUnit\Framework\Attributes\Test;

/**
 * RecordingMailboxSeeder（メールボックスの確認・撮影用）のテスト。
 * 設計: docs/design/mailbox/db.md 7 節
 */
class RecordingMailboxTest extends RecordingTestCase
{
    private int $playerId;

    private string $myId;

    private string $token;

    private string $connection;

    public function beginDatabaseTransaction(): void
    {
        // API が自前でトランザクションを張るため自動ラップしない（tearDown で片付ける）
    }

    protected function setUp(): void
    {
        parent::setUp();

        ['player' => $player, 'token' => $this->token] = $this->signUpPlayer();
        $this->playerId = $player->id;
        $this->myId = $player->my_id;
        $this->connection = $this->playerConnection($this->playerId);
        $this->deleteInitialGrant($this->playerId);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        foreach (['trx_wallet', 'trx_stamina'] as $table) {
            try {
                DB::connection($this->connection)->table($table)->where('sys_player_id', $this->playerId)->delete();
            } catch (\Throwable) {
                // 無いテーブルは対象外
            }
        }
        putenv(RecordingMailboxSeeder::ENV_PLAYER_MY_ID);
        ApiSession::clearForTest();

        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $mst = DB::connection('master');
        $mst->table('mst_mailbox_content')->where('mst_mailbox_id', 'like', 'rec\\_mail\\_%')->delete();
        $mst->table('mst_mailbox')->where('id', 'like', 'rec\\_mail\\_%')->delete();
        $mst->table('mst_message__l10n')->where('mst_message_id', 'like', 'rec\\_mail\\_%')->delete();
        $mst->table('mst_message')->where('id', 'like', 'rec\\_mail\\_%')->delete();
        DB::connection($this->connection)->table('trx_mailbox')->where('sys_player_id', $this->playerId)->delete();
        $this->refreshMstCache();
    }

    private function seedMailbox(): void
    {
        putenv(RecordingMailboxSeeder::ENV_PLAYER_MY_ID.'='.$this->myId);
        $this->runSeeder(RecordingMailboxSeeder::class);
        $this->refreshMstCache();
    }

    /** @return array<string, object> mst_mailbox_id（接頭辞なし）をキーにした受信箱の行 */
    private function inbox(): array
    {
        $rows = DB::connection($this->connection)->table('trx_mailbox')
            ->where('sys_player_id', $this->playerId)->where('mst_mailbox_id', 'like', 'rec\\_mail\\_%')->get();
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[substr($row->mst_mailbox_id, strlen(RecordingMailboxSeeder::ID_PREFIX))] = $row;
        }

        return $byKey;
    }

    /** @return list<int> */
    private function mstCounts(): array
    {
        $mst = DB::connection('master');

        return [
            $mst->table('mst_message')->where('id', 'like', 'rec\\_mail\\_%')->count(),
            $mst->table('mst_message__l10n')->where('mst_message_id', 'like', 'rec\\_mail\\_%')->count(),
            $mst->table('mst_mailbox')->where('id', 'like', 'rec\\_mail\\_%')->count(),
            $mst->table('mst_mailbox_content')->where('mst_mailbox_id', 'like', 'rec\\_mail\\_%')->count(),
        ];
    }

    private function startFreshRequest(): void
    {
        ApiSession::clearForTest();
        app(QueryManager::class)->clear();
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
    }

    #[Test]
    public function 二回流しても行は増えない(): void
    {
        $this->seedMailbox();
        $first = [$this->mstCounts(), count($this->inbox())];
        $this->seedMailbox();

        $this->assertSame($first, [$this->mstCounts(), count($this->inbox())]);
        $this->assertSame([9, 9, 9, 9], $this->mstCounts());
        $this->assertSame(9, count($this->inbox()));
    }

    #[Test]
    public function 本番相当の環境では流れない(): void
    {
        putenv(RecordingMailboxSeeder::ENV_PLAYER_MY_ID.'='.$this->myId);
        $this->app->instance('env', 'production');

        try {
            $this->app->make(RecordingMailboxSeeder::class)->run();
            $this->fail('本番相当の環境で動いた');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('production', $e->getMessage());
        }
        $this->assertSame([0, 0, 0, 0], $this->mstCounts());
        $this->assertSame([], $this->inbox());
    }

    #[Test]
    public function 種類ごとの状態が設計どおりに入る(): void
    {
        $this->seedMailbox();
        $inbox = $this->inbox();
        $now = time();

        // 未読
        $this->assertFalse((bool) $inbox['unread']->is_opened);
        $this->assertNull($inbox['unread']->read_at);
        // 既読
        $this->assertTrue((bool) $inbox['opened']->is_opened);
        $this->assertNotNull($inbox['opened']->read_at);
        $this->assertFalse((bool) $inbox['opened']->is_received);
        // 受け取り済み
        $this->assertTrue((bool) $inbox['received']->is_received);
        $this->assertNotNull($inbox['received']->received_at);
        // ロック済み
        $this->assertTrue((bool) $inbox['locked']->is_protected);
        // 期限が近い（数分後）
        $diff = strtotime($inbox['expiring']->expires_at) - $now;
        $this->assertGreaterThanOrEqual(4 * 60, $diff);
        $this->assertLessThanOrEqual(5 * 60, $diff);
        // 期限切れ（過去・削除前）。mst 側は expires_in_days = 30 のまま、trx 側の expires_at だけが過去になる
        $this->assertLessThan($now, strtotime($inbox['expired']->expires_at));
        $this->assertFalse((bool) $inbox['expired']->is_delete);
        // 論理削除済み
        $this->assertTrue((bool) $inbox['deleted']->is_delete);
        // 無期限・添付なし
        $this->assertNull($inbox['no_expiry']->expires_at);
        $this->assertSame(0, DB::connection('master')->table('mst_mailbox_content')->where('mst_mailbox_id', 'rec_mail_no_expiry')->count());
        // content_quantity が 1 以外
        $this->assertSame(
            2,
            DB::connection('master')->table('mst_mailbox_content')->where('mst_mailbox_id', 'rec_mail_multi_quantity')->where('content_quantity', '!=', 1)->count(),
        );
        // 文言（ja）・id の規則・送信者・custom_params 無し
        $this->assertSame(9, DB::connection('master')->table('mst_message__l10n')->where('mst_message_id', 'like', 'rec\\_mail\\_%')->where('language', 'ja')->count());
        $this->assertSame('rec_mail_unread:gold:gold', DB::connection('master')->table('mst_mailbox_content')->where('mst_mailbox_id', 'rec_mail_unread')->value('id'));
        $this->assertSame(['system'], DB::connection('master')->table('mst_mailbox')->where('id', 'like', 'rec\\_mail\\_%')->distinct()->pluck('sender_type')->all());
        $this->assertSame(3, DB::connection('master')->table('mst_mailbox')->where('id', 'like', 'rec\\_mail\\_%')->distinct()->count('priority'));
        $this->assertNull($inbox['unread']->custom_params);
    }

    #[Test]
    public function 流し直すと状態が初期値に戻る(): void
    {
        $this->seedMailbox();
        DB::connection($this->connection)->table('trx_mailbox')->where('sys_player_id', $this->playerId)
            ->where('mst_mailbox_id', 'rec_mail_unread')->update(['is_received' => true]);

        $this->seedMailbox();

        $this->assertFalse((bool) $this->inbox()['unread']->is_received);
    }

    #[Test]
    public function プレイヤーの指定が無いときはmstだけ入れて受信箱は書かない(): void
    {
        putenv(RecordingMailboxSeeder::ENV_PLAYER_MY_ID);
        $this->runSeeder(RecordingMailboxSeeder::class);

        $this->assertSame([9, 9, 9, 9], $this->mstCounts());
        $this->assertSame([], $this->inbox());
    }

    #[Test]
    public function リセットで録画用のメールが消え_他の行は残る(): void
    {
        $this->seedMailbox();
        DB::connection($this->connection)->table('trx_mailbox')->insert([
            'sys_player_id' => $this->playerId, 'mst_mailbox_id' => 'other_mail', 'expires_at' => null,
        ]);

        $this->runSeeder(RecordingResetSeeder::class);

        $this->assertSame([0, 0, 0, 0], $this->mstCounts());
        $this->assertSame([], $this->inbox());
        $this->assertSame(1, DB::connection($this->connection)->table('trx_mailbox')->where('mst_mailbox_id', 'other_mail')->count());
    }

    #[Test]
    public function 既定のシナリオには入らない(): void
    {
        $this->assertNotContains(RecordingMailboxSeeder::class, RecordingSeeder::defaultScenarios());
        $this->assertInstanceOf(RecordingScenarioSeeder::class, new RecordingMailboxSeeder);
    }

    #[Test]
    public function 一覧は期限切れと削除済みを除いて返す(): void
    {
        $this->seedMailbox();
        $this->startFreshRequest();

        $response = $this->postJson('/api/mailbox/list', [], $this->authHeaders($this->token));

        $response->assertOk();
        $keys = collect($response->json('mailbox_list'))->pluck('mst_mailbox_id')->sort()->values()->all();
        $this->assertSame([
            'rec_mail_expiring', 'rec_mail_locked', 'rec_mail_multi_quantity', 'rec_mail_no_expiry',
            'rec_mail_opened', 'rec_mail_received', 'rec_mail_unread',
        ], $keys);
        $unread = collect($response->json('mailbox_list'))->firstWhere('mst_mailbox_id', 'rec_mail_unread');
        $this->assertSame('【録画用】未読のお知らせ', $unread['title']);
    }

    #[Test]
    public function 受け取ると付与され受け取り済みになる(): void
    {
        $this->seedMailbox();
        $id = $this->inbox()['unread']->id;
        $this->startFreshRequest();

        $response = $this->postJson('/api/mailbox/receive', ['trx_mailbox_id' => $id], $this->authHeaders($this->token));

        $response->assertOk();
        $this->assertTrue((bool) $this->inbox()['unread']->is_received);
        $wallet = DB::connection($this->connection)->table('trx_wallet')
            ->where('sys_player_id', $this->playerId)->where('mst_item_id', 'gold')->first();
        $this->assertSame(1000, (int) $wallet->free_amount + (int) $wallet->paid_amount);
    }

    #[Test]
    public function 期限切れと削除済みは受け取れない(): void
    {
        $this->seedMailbox();

        foreach (['expired', 'deleted'] as $key) {
            $id = $this->inbox()[$key]->id;
            $this->startFreshRequest();
            $this->postJson('/api/mailbox/receive', ['trx_mailbox_id' => $id], $this->authHeaders($this->token))
                ->assertStatus(299);
            $this->assertFalse((bool) $this->inbox()[$key]->is_received, $key);
        }
    }
}
