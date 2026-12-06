<?php

namespace Tests\Feature\Recording;

use App\Persistence\ApiSession;
use Database\Seeders\Recording\RecordingScenarioSeeder;
use Database\Seeders\Recording\RecordingSeeder;
use Database\Seeders\Recording\Scenarios\RecordingNotificationManySeeder;
use Database\Seeders\Recording\Scenarios\RecordingNotificationSeeder;
use Database\Seeders\Recording\Scenarios\RecordingResetSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * RecordingNotificationSeeder・RecordingNotificationManySeeder（通知の確認・撮影用）のテスト。
 * 設計: docs/design/notification/db.md 8 節
 */
class RecordingNotificationTest extends RecordingTestCase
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
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        putenv(RecordingNotificationSeeder::ENV_PLAYER_MY_ID);
        ApiSession::clearForTest();

        parent::tearDown();
    }

    private function cleanUp(): void
    {
        DB::connection($this->connection)->table('trx_notification')->where('sys_player_id', $this->playerId)->delete();
    }

    /** @param class-string $seeder */
    private function seedNotifications(string $seeder): void
    {
        putenv(RecordingNotificationSeeder::ENV_PLAYER_MY_ID.'='.$this->myId);
        $this->runSeeder($seeder);
    }

    private function rowCount(): int
    {
        return DB::connection($this->connection)->table('trx_notification')->where('sys_player_id', $this->playerId)->count();
    }

    #[Test]
    public function 二回流しても行は増えない(): void
    {
        $this->seedNotifications(RecordingNotificationSeeder::class);
        $this->seedNotifications(RecordingNotificationSeeder::class);

        $this->assertSame(6, $this->rowCount());
    }

    #[Test]
    public function 未読3既読3で長い本文を含み_一覧に許可リストのpayloadが返る(): void
    {
        $this->seedNotifications(RecordingNotificationSeeder::class);

        $response = $this->postJson('/api/notification/list', [], $this->authHeaders($this->token));

        $response->assertOk();
        $this->assertSame(3, $response->json('unread_count'));
        $list = $response->json('notification_list');
        $this->assertCount(6, $list);
        $this->assertSame(3, count(array_filter($list, fn (array $n): bool => $n['is_read'])));
        $this->assertSame('friend_apply_received', $list[0]['type']);
        $this->assertGreaterThan(100, max(array_map(fn (array $n): int => mb_strlen($n['body']), $list)));
        $this->assertStringNotContainsString('"payload":[]', $response->getContent());
        $this->assertStringNotContainsString('sys_player_id', $response->getContent());
    }

    #[Test]
    public function 流し直すと既読の状態が初期値に戻る(): void
    {
        $this->seedNotifications(RecordingNotificationSeeder::class);
        DB::connection($this->connection)->table('trx_notification')->where('sys_player_id', $this->playerId)->update(['is_read' => true]);

        $this->seedNotifications(RecordingNotificationSeeder::class);

        $this->assertSame(3, DB::connection($this->connection)->table('trx_notification')
            ->where('sys_player_id', $this->playerId)->where('is_read', false)->count());
    }

    #[Test]
    public function 大量のシーダーは未読105件で_一覧は100件(): void
    {
        $this->seedNotifications(RecordingNotificationManySeeder::class);
        $this->seedNotifications(RecordingNotificationManySeeder::class);

        $this->assertSame(105, $this->rowCount());
        $response = $this->postJson('/api/notification/list', [], $this->authHeaders($this->token));
        $response->assertOk();
        $this->assertSame(105, $response->json('unread_count'));
        $this->assertCount(100, $response->json('notification_list'));
    }

    #[Test]
    public function プレイヤーの指定が無いときは何も書かない(): void
    {
        putenv(RecordingNotificationSeeder::ENV_PLAYER_MY_ID);
        $this->runSeeder(RecordingNotificationSeeder::class);

        $this->assertSame(0, $this->rowCount());
    }

    #[Test]
    public function 本番相当の環境では流れない(): void
    {
        putenv(RecordingNotificationSeeder::ENV_PLAYER_MY_ID.'='.$this->myId);
        $this->app->instance('env', 'production');

        try {
            $this->app->make(RecordingNotificationSeeder::class)->run();
            $this->fail('本番相当の環境で動いた');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('production', $e->getMessage());
        }
        $this->assertSame(0, $this->rowCount());
    }

    #[Test]
    public function リセットで録画用の通知が消え_他の通知は残る(): void
    {
        $this->seedNotifications(RecordingNotificationSeeder::class);
        DB::connection($this->connection)->table('trx_notification')->insert([
            'sys_player_id' => $this->playerId, 'type' => 'friend_apply_received', 'title' => '本物の通知',
            'body' => '本文', 'payload' => null, 'is_read' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->runSeeder(RecordingResetSeeder::class);

        $this->assertSame(1, $this->rowCount());
    }

    #[Test]
    public function 既定のシナリオには入らない(): void
    {
        $this->assertNotContains(RecordingNotificationSeeder::class, RecordingSeeder::defaultScenarios());
        $this->assertNotContains(RecordingNotificationManySeeder::class, RecordingSeeder::defaultScenarios());
        $this->assertInstanceOf(RecordingScenarioSeeder::class, new RecordingNotificationSeeder);
        $this->assertInstanceOf(RecordingScenarioSeeder::class, new RecordingNotificationManySeeder);
    }
}
