<?php

namespace Tests\Feature\Chat;

use App\Domain\Chat\Responses\GuildRoomResponse;
use App\Domain\Chat\UseCases\GuildRoomUseCase;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Persistence\ApiSession;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * GuildRoomUseCase のテスト
 *
 * 未加入なら部屋を作らせず、加入していれば所属ギルドの部屋を取得（無ければ作成）する。
 */
class GuildRoomUseCaseTest extends TestCase
{
    use RefreshMultipleDatabases;

    public function beginDatabaseTransaction(): void
    {
        // UseCaseが自前でトランザクションを張るため自動ラップしない
    }

    /** このテストで作ったギルド（後片付け用） */
    private ?int $createdGuildId = null;

    protected function tearDown(): void
    {
        // 他のテスト・開発用データを巻き込まないよう、作ったギルドの行だけを消す
        if ($this->createdGuildId !== null) {
            $system = DB::connection('system');
            $roomIds = $system->table('sys_chat_room')->where('sys_guild_id', $this->createdGuildId)->pluck('id');
            $system->table('sys_chat_message')->whereIn('chat_room_id', $roomIds)->delete();
            $system->table('sys_chat_room_member')->whereIn('chat_room_id', $roomIds)->delete();
            $system->table('sys_chat_room')->whereIn('id', $roomIds)->delete();
            $system->table('sys_guild_member')->where('sys_guild_id', $this->createdGuildId)->delete();
            $system->table('sys_guild')->where('id', $this->createdGuildId)->delete();
        }

        parent::tearDown();
    }

    private function useSession(int $sysPlayerId): void
    {
        ApiSession::clearForTest();
        ApiSession::setSysPlayerId($sysPlayerId);
    }

    #[Test]
    public function ギルド未加入なら_cha_t_no_t_guil_d_membe_rを投げ部屋を作らない(): void
    {
        ['player' => $player] = $this->signUpPlayer();
        $this->useSession($player->id);

        try {
            app(GuildRoomUseCase::class)->handle($player->id);
            $this->fail('GameException が投げられるはず');
        } catch (GameException $e) {
            $this->assertSame(GameErrorCode::CHAT_NOT_GUILD_MEMBER, $e->getErrorCode());
        }

        $this->assertSame(0, DB::connection('system')->table('sys_chat_room')->count());
    }

    #[Test]
    public function ギルドに入っていれば所属ギルドの部屋を返し再度呼んでも同じ部屋になる(): void
    {
        ['player' => $master, 'token' => $masterToken] = $this->signUpPlayer();
        $guildId = (int) $this->withHeaders($this->authHeaders($masterToken))
            ->postJson('/api/guild/create', ['name' => 'Guild '.uniqid(), 'description' => 'chat'])
            ->assertOk()
            ->json('sys_guild_id');

        $this->createdGuildId = $guildId;
        $this->useSession($master->id);
        $first = app(GuildRoomUseCase::class)->handle($master->id);
        $second = app(GuildRoomUseCase::class)->handle($master->id);

        $this->assertInstanceOf(GuildRoomResponse::class, $first);
        $this->assertSame('guild', $first->toArray()['room']['type']);
        $this->assertSame($first->toArray()['room']['sys_chat_room_id'], $second->toArray()['room']['sys_chat_room_id']);
        $this->assertSame(1, DB::connection('system')->table('sys_chat_room')->where('sys_guild_id', $guildId)->count());
    }
}
