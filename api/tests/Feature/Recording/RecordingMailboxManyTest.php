<?php

namespace Tests\Feature\Recording;

use App\Persistence\ApiSession;
use Database\Seeders\Recording\Scenarios\RecordingMailboxManySeeder;
use Database\Seeders\Recording\Scenarios\RecordingMailboxSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\UnitOfWork\Persistence\QueryManager;
use PHPUnit\Framework\Attributes\Test;

/**
 * RecordingMailboxManySeeder（件数の多いメールボックスの確認・計測用）のテスト。
 * 件数・既読の配分・接頭辞の続き・流し直しで増えないことを確かめる。
 */
class RecordingMailboxManyTest extends RecordingTestCase
{
    private int $playerId;

    private string $myId;

    private string $token;

    private string $connection;

    public function beginDatabaseTransaction(): void
    {
        // シーダーが自前で書くため自動ラップしない（tearDown で片付ける）
    }

    protected function setUp(): void
    {
        parent::setUp();

        ['player' => $player, 'token' => $this->token] = $this->signUpPlayer();
        $this->playerId = $player->getId();
        $this->myId = $player->getMyId();
        $this->connection = $this->playerConnection($this->playerId);
        $this->deleteInitialGrant($this->playerId);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        putenv(RecordingMailboxManySeeder::ENV_PLAYER_MY_ID);
        ApiSession::clearForTest();

        parent::tearDown();
    }

    #[Test]
    public function 受信箱に60通を入れ_既読と未読を交互にし_流し直しても増えない(): void
    {
        $this->seedMany();
        $this->seedMany();

        $rows = DB::connection($this->connection)->table('trx_mailbox')
            ->where('sys_player_id', $this->playerId)
            ->where('mst_mailbox_id', 'like', 'rec\\_mail\\_many\\_%')
            ->get();

        $this->assertCount(RecordingMailboxManySeeder::COUNT, $rows);
        $this->assertSame(30, $rows->where('is_opened', true)->count());
        $this->assertSame(30, $rows->where('is_opened', false)->count());
        $this->assertSame(
            RecordingMailboxManySeeder::COUNT,
            DB::connection('master')->table('mst_mailbox')->where('id', 'like', 'rec\\_mail\\_many\\_%')->count(),
        );
    }

    #[Test]
    public function 録画用の接頭辞の続きで_リセットの対象になる(): void
    {
        $this->assertSame(RecordingMailboxSeeder::ID_PREFIX.'many_001', RecordingMailboxManySeeder::mailId(1));
        $this->assertStringStartsWith(RecordingMailboxSeeder::ID_PREFIX, RecordingMailboxManySeeder::mailId(RecordingMailboxManySeeder::COUNT));
    }

    /** 一覧の API が 60 通を返すことを確かめる（マスターの参照切れや絞り込みの不整合を見つけるため） */
    #[Test]
    public function 一覧の応答に60通が載る(): void
    {
        $this->seedMany();
        $this->startFreshRequest();

        $response = $this->postJson('/api/mailbox/list', [], $this->authHeaders($this->token));

        $response->assertOk();
        $many = collect($response->json('mailbox_list'))
            ->filter(fn (array $mail): bool => str_starts_with($mail['mst_mailbox_id'], 'rec_mail_many_'));
        $this->assertCount(RecordingMailboxManySeeder::COUNT, $many);
        $this->assertSame(
            RecordingMailboxManySeeder::COUNT,
            $many->filter(fn (array $mail): bool => str_starts_with($mail['title'], '【録画用】大量のメール'))->count(),
        );
    }

    private function startFreshRequest(): void
    {
        ApiSession::clearForTest();
        app(QueryManager::class)->clear();
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
    }

    private function seedMany(): void
    {
        putenv(RecordingMailboxManySeeder::ENV_PLAYER_MY_ID.'='.$this->myId);
        $this->runSeeder(RecordingMailboxManySeeder::class);
        $this->refreshMstCache();
    }

    private function cleanUp(): void
    {
        $mst = DB::connection('master');
        $mst->table('mst_mailbox_content')->where('mst_mailbox_id', 'like', 'rec\\_mail\\_many\\_%')->delete();
        $mst->table('mst_mailbox')->where('id', 'like', 'rec\\_mail\\_many\\_%')->delete();
        $mst->table('mst_message__l10n')->where('mst_message_id', 'like', 'rec\\_mail\\_many\\_%')->delete();
        $mst->table('mst_message')->where('id', 'like', 'rec\\_mail\\_many\\_%')->delete();
        DB::connection($this->connection)->table('trx_mailbox')->where('sys_player_id', $this->playerId)->delete();
        $this->refreshMstCache();
    }
}
