<?php

namespace Tests\Feature\Domain\Guild;

use App\Domain\Guild\UseCases\DetailUseCase;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Persistence\ApiSession;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * ギルド詳細取得 UseCase のテスト
 *
 * ギルドの列と、メンバーの行から数えた current_members が Response に載ること、
 * 説明が null のときの空文字、存在しないギルドの業務エラーを確かめる。
 *
 * 行は RefreshMultipleDatabases のトランザクションに包まれ、テスト後にロールバックされる。
 * ギルド一覧の件数を数えるテストなど、他のテストの状態には残らない。
 */
class DetailUseCaseTest extends TestCase
{
    use RefreshMultipleDatabases;

    protected function setUp(): void
    {
        parent::setUp();

        ApiSession::clearForTest();
        $this->app->forgetScopedInstances();
    }

    #[Test]
    public function ギルドの内容とメンバー数を返す(): void
    {
        $guildId = $this->insertGuild('detail-guild-'.uniqid(), '説明文', level: 5, exp: 1200, maxMembers: 40);
        $basePlayerId = $this->nonExistentId('sys_guild_member', 'system', 'sys_player_id') + 100000;
        $this->insertMember($guildId, $basePlayerId, 'master');
        $this->insertMember($guildId, $basePlayerId + 1, 'member');
        $this->insertMember($guildId, $basePlayerId + 2, 'member');
        // 別のギルドのメンバーは数えない
        $otherGuildId = $this->insertGuild('detail-other-'.uniqid());
        $this->insertMember($otherGuildId, $basePlayerId + 3, 'master');

        $response = app(DetailUseCase::class)->handle($guildId);

        $array = $response->toArray();
        $this->assertSame($guildId, $array['sys_guild_id']);
        $this->assertStringStartsWith('detail-guild-', $array['name']);
        $this->assertSame('説明文', $array['description']);
        $this->assertSame(5, $array['level']);
        $this->assertSame(1200, $array['exp']);
        $this->assertSame(40, $array['max_members']);
        $this->assertSame(3, $array['current_members']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $array['created_at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $array['updated_at']);
    }

    #[Test]
    public function 説明が無いギルドは空文字で返し_メンバーがいなければ0人(): void
    {
        $guildId = $this->insertGuild('detail-empty-'.uniqid());

        $array = app(DetailUseCase::class)->handle($guildId)->toArray();

        $this->assertSame('', $array['description']);
        $this->assertSame(1, $array['level']);
        $this->assertSame(0, $array['exp']);
        $this->assertSame(30, $array['max_members']);
        $this->assertSame(0, $array['current_members']);
    }

    #[Test]
    public function 存在しないギルドは業務エラーになる(): void
    {
        $guildId = $this->nonExistentId('sys_guild');

        try {
            app(DetailUseCase::class)->handle($guildId);
            $this->fail('GameException が投げられなかった');
        } catch (GameException $e) {
            $this->assertSame(GameErrorCode::GUILD_NOT_FOUND, $e->getErrorCode());
            $this->assertSame("Guild not found: {$guildId}", $e->getMessage());
        }
    }

    private function insertGuild(string $name, ?string $description = null, int $level = 1, int $exp = 0, int $maxMembers = 30): int
    {
        return (int) DB::connection('system')->table('sys_guild')->insertGetId([
            'name' => $name,
            'description' => $description,
            'level' => $level,
            'exp' => $exp,
            'max_members' => $maxMembers,
        ]);
    }

    private function insertMember(int $guildId, int $sysPlayerId, string $role): void
    {
        DB::connection('system')->table('sys_guild_member')->insert([
            'sys_guild_id' => $guildId,
            'sys_player_id' => $sysPlayerId,
            'role' => $role,
            'joined_at' => '2026-03-15 12:00:00',
        ]);
    }
}
