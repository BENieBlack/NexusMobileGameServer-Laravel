<?php

namespace Tests\Feature\Notification;

use App\Domain\Notification\Constants\NotificationConst;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * ゲーム内通知のエンドポイントのテスト
 *
 * 通知はプレイヤーごとのシャードに入る。IDだけで既読にできてしまうと
 * 他人の通知を潰せるため、所有者の判定を重点的に固定する。
 */
class NotificationEndpointTest extends TestCase
{
    use RefreshMultipleDatabases;

    private int $sysPlayerId;

    private string $token;

    private string $connection;

    public function beginDatabaseTransaction(): void
    {
        // UseCaseが自前でトランザクションを張るため自動ラップしない
    }

    protected function setUp(): void
    {
        parent::setUp();

        ['player' => $player, 'token' => $token] = $this->signUpPlayer();
        $this->sysPlayerId = $player->id;
        $this->token = $token;
        $this->connection = $this->playerConnection($this->sysPlayerId);
    }

    protected function tearDown(): void
    {
        DB::connection($this->connection)->table('trx_notification')
            ->where('sys_player_id', $this->sysPlayerId)->delete();

        parent::tearDown();
    }

    #[Test]
    public function 通知一覧と未読数を取得できる(): void
    {
        $this->makeNotification('friend_apply_received', 'フレンド申請');
        $this->makeNotification('mailbox_received', 'メールが届きました', isRead: true);

        $response = $this->postJson('/api/notification/list', [], $this->authHeaders($this->token));

        $response->assertOk();
        $this->assertCount(2, $response->json('notification_list'));
        $this->assertSame(1, $response->json('unread_count'));
        // 新しいものから返す
        $this->assertSame('mailbox_received', $response->json('notification_list.0.type'));
    }

    #[Test]
    public function 未読だけに絞れる(): void
    {
        $this->makeNotification('friend_apply_received', 'フレンド申請');
        $this->makeNotification('mailbox_received', 'メール', isRead: true);

        $response = $this->postJson('/api/notification/list', ['only_unread' => 1], $this->authHeaders($this->token));

        $response->assertOk();
        $this->assertCount(1, $response->json('notification_list'));
        $this->assertSame('friend_apply_received', $response->json('notification_list.0.type'));
    }

    #[Test]
    public function 通知に付随データが載る(): void
    {
        $this->makeNotification('friend_apply_received', 'フレンド申請', payload: ['sys_friend_apply_id' => 9]);

        $response = $this->postJson('/api/notification/list', [], $this->authHeaders($this->token));

        $response->assertOk();
        $this->assertSame(['sys_friend_apply_id' => 9], $response->json('notification_list.0.payload'));
    }

    #[Test]
    public function 一覧は新しい順に最大100件で_未読数は全体を返す(): void
    {
        // 古い 30 件は既読、新しい 120 件は未読（合計 150 件）
        $this->bulkInsert(30, isRead: true);
        $this->bulkInsert(120, isRead: false, startNumber: 31);

        $response = $this->postJson('/api/notification/list', [], $this->authHeaders($this->token));

        $response->assertOk();
        $list = $response->json('notification_list');
        $this->assertCount(NotificationConst::LIST_LIMIT, $list);
        $this->assertSame(120, $response->json('unread_count'));
        // 新しい順（最新は 150 件目、最後は 51 件目）
        $this->assertSame('通知150', $list[0]['title']);
        $this->assertSame('通知51', $list[99]['title']);
        $ids = array_column($list, 'trx_notification_id');
        $sorted = $ids;
        rsort($sorted);
        $this->assertSame($sorted, $ids);
    }

    #[Test]
    public function 未読だけの絞り込みは未読を絞ってから100件にする(): void
    {
        $this->bulkInsert(120, isRead: false);

        $response = $this->postJson('/api/notification/list', ['only_unread' => true], $this->authHeaders($this->token));

        $response->assertOk();
        $list = $response->json('notification_list');
        $this->assertCount(100, $list);
        $this->assertSame('通知120', $list[0]['title']);
        $this->assertSame(120, $response->json('unread_count'));
    }

    #[Test]
    public function 最新の100件がすべて既読でも古い未読が未読の絞り込みに出る(): void
    {
        $this->bulkInsert(5, isRead: false);
        $this->bulkInsert(100, isRead: true, startNumber: 6);

        $response = $this->postJson('/api/notification/list', ['only_unread' => true], $this->authHeaders($this->token));

        $response->assertOk();
        $this->assertCount(5, $response->json('notification_list'));
        $this->assertSame(5, $response->json('unread_count'));
    }

    #[Test]
    public function 保存済みのpayloadの内部_i_dは返さない(): void
    {
        $this->makeNotification('friend_apply_received', 'フレンド申請', payload: [
            'sys_friend_apply_id' => 9,
            'sender_sys_player_id' => 12345,
        ]);
        $this->makeNotification('guild_apply_received', 'ギルド申請', payload: [
            'sys_guild_apply_id' => 7,
            'sys_guild_id' => 3,
            'applicant_sys_player_id' => 12345,
            'sys_player_id' => 12345,
        ]);

        $response = $this->postJson('/api/notification/list', [], $this->authHeaders($this->token));

        $response->assertOk();
        // JSON 列はキーの順が保証されないので、順を問わず比べる
        $this->assertEquals(['sys_guild_apply_id' => 7, 'sys_guild_id' => 3], $response->json('notification_list.0.payload'));
        $this->assertSame(['sys_friend_apply_id' => 9], $response->json('notification_list.1.payload'));
        $this->assertStringNotContainsString('sys_player_id', $response->getContent());
    }

    #[Test]
    public function 空のpayloadは空のオブジェクトで返す(): void
    {
        $this->makeNotification('friend_apply_received', 'payloadなし');
        // 許可リストに無い種別は、キーがあっても空になる
        $this->makeNotification('mailbox_received', '許可リストに無い種別', payload: ['sys_player_id' => 1]);

        $response = $this->postJson('/api/notification/list', [], $this->authHeaders($this->token));

        $response->assertOk();
        $this->assertStringContainsString('"payload":{}', $response->getContent());
        $this->assertStringNotContainsString('"payload":[]', $response->getContent());
    }

    #[Test]
    public function すべて既読は一覧に出ていない未読も既読にする(): void
    {
        $this->bulkInsert(105, isRead: false);

        $response = $this->postJson('/api/notification/read_all', [], $this->authHeaders($this->token));

        $response->assertOk();
        $this->assertSame(0, $response->json('unread_count'));
        $this->assertSame(0, DB::connection($this->connection)->table('trx_notification')
            ->where('sys_player_id', $this->sysPlayerId)->where('is_read', false)->count());
    }

    #[Test]
    public function 同じ冪等キーのすべて既読の再送は保存済みの応答を返す(): void
    {
        $this->makeNotification('friend_apply_received', 'フレンド申請');
        $headers = $this->authHeaders($this->token) + ['X-Unique-Request-Identifier' => 'notification-read-all-'.uniqid()];

        $first = $this->postJson('/api/notification/read_all', [], $headers);
        $second = $this->postJson('/api/notification/read_all', [], $headers);

        $first->assertOk()->assertHeader('X-Idempotency-Cache', 'MISS');
        $second->assertOk()->assertHeader('X-Idempotency-Cache', 'HIT');
        $this->assertSame($first->json(), $second->json());
    }

    #[Test]
    public function 同じ冪等キーの既読の再送は保存済みの応答を返す(): void
    {
        $id = $this->makeNotification('friend_apply_received', 'フレンド申請');
        $headers = $this->authHeaders($this->token) + ['X-Unique-Request-Identifier' => 'notification-read-'.uniqid()];

        $first = $this->postJson('/api/notification/read', ['trx_notification_id' => $id], $headers);
        $second = $this->postJson('/api/notification/read', ['trx_notification_id' => $id], $headers);

        $first->assertOk()->assertHeader('X-Idempotency-Cache', 'MISS');
        $second->assertOk()->assertHeader('X-Idempotency-Cache', 'HIT');
        $this->assertSame(0, $second->json('unread_count'));
    }

    #[Test]
    public function 通知を既読にできる(): void
    {
        $id = $this->makeNotification('friend_apply_received', 'フレンド申請');

        $response = $this->postJson(
            '/api/notification/read',
            ['trx_notification_id' => $id],
            $this->authHeaders($this->token)
        );

        $response->assertOk();
        $this->assertSame(0, $response->json('unread_count'));
        $this->assertTrue((bool) $this->findNotification($id)->is_read);
        $this->assertNotNull($this->findNotification($id)->read_at);
    }

    #[Test]
    public function 他人の通知は既読にできない(): void
    {
        ['player' => $other] = $this->signUpPlayer();
        $othersId = $this->makeNotification('mailbox_received', 'メール', sysPlayerId: $other->id);

        $this->postJson(
            '/api/notification/read',
            ['trx_notification_id' => $othersId],
            $this->authHeaders($this->token)
        )->assertOk();

        $row = DB::connection($this->playerConnection($other->id))
            ->table('trx_notification')->where('id', $othersId)->first();

        $this->assertFalse((bool) $row->is_read, '他人の通知は未読のまま');

        DB::connection($this->playerConnection($other->id))
            ->table('trx_notification')->where('sys_player_id', $other->id)->delete();
    }

    #[Test]
    public function 全件を既読にできる(): void
    {
        $this->makeNotification('friend_apply_received', 'フレンド申請');
        $this->makeNotification('mailbox_received', 'メール');

        $response = $this->postJson('/api/notification/read_all', [], $this->authHeaders($this->token));

        $response->assertOk();
        $this->assertSame(0, $response->json('unread_count'));
        $this->assertSame(0, DB::connection($this->connection)->table('trx_notification')
            ->where('sys_player_id', $this->sysPlayerId)->where('is_read', false)->count());
    }

    #[Test]
    public function 存在しない通知の既読はエラーにしない(): void
    {
        // 二重タップや古い通知の再送で落とさない
        $this->postJson(
            '/api/notification/read',
            ['trx_notification_id' => 999999],
            $this->authHeaders($this->token)
        )->assertOk();
    }

    #[Test]
    public function 通知の指定が無いリクエストは弾く(): void
    {
        $this->postJson('/api/notification/read', [], $this->authHeaders($this->token))
            ->assertUnprocessable();
    }

    #[Test]
    public function 認証なしでは通知を扱えない(): void
    {
        $this->postJson('/api/notification/list')->assertUnauthorized();
        $this->postJson('/api/notification/read', ['trx_notification_id' => 1])->assertUnauthorized();
        $this->postJson('/api/notification/read_all')->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makeNotification(
        string $type,
        string $title,
        bool $isRead = false,
        array $payload = [],
        ?int $sysPlayerId = null,
    ): int {
        $sysPlayerId ??= $this->sysPlayerId;

        return DB::connection($this->playerConnection($sysPlayerId))
            ->table('trx_notification')
            ->insertGetId([
                'sys_player_id' => $sysPlayerId,
                'type' => $type,
                'title' => $title,
                'body' => '本文',
                'payload' => $payload === [] ? null : json_encode($payload),
                'is_read' => $isRead,
                'read_at' => $isRead ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * 「通知{番号}」という題名の通知を番号の昇順（古い順）に入れる
     */
    private function bulkInsert(int $count, bool $isRead, int $startNumber = 1): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'sys_player_id' => $this->sysPlayerId,
                'type' => 'friend_apply_received',
                'title' => '通知'.($startNumber + $i),
                'body' => '本文',
                'payload' => null,
                'is_read' => $isRead,
                'read_at' => $isRead ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::connection($this->connection)->table('trx_notification')->insert($chunk);
        }
    }

    private function findNotification(int $id): object
    {
        $row = DB::connection($this->connection)->table('trx_notification')->where('id', $id)->first();

        $this->assertNotNull($row);

        return $row;
    }
}
