<?php

namespace Tests\Feature\Repositories\System;

use App\Persistence\ApiSession;
use Illuminate\Support\Facades\DB;
use NexusGuild\Constants\GuildRole;
use NexusGuild\Repositories\GuildMemberRepositoryInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * GuildMemberRepositoryAdapter のテスト
 *
 * パッケージ層の GuildMemberRepositoryInterface の実装。
 * Model から DTO への詰め替え、行が無いときの null、書き込みがDBに届くこと、
 * 行ロック付きの読み取り（トランザクション内でのみ使える）を確かめる。
 *
 * 行は RefreshMultipleDatabases のトランザクションに包まれ、テスト後にロールバックされる。
 * ギルド・メンバー・プレイヤーのIDは、その時点で存在しない値から採番して他のデータと混ぜない。
 * ログイン中のプレイヤーは置かず、キャッシュを通さない読み取りの経路を確かめる。
 */
class GuildMemberRepositoryAdapterTest extends TestCase
{
    use RefreshMultipleDatabases;

    private GuildMemberRepositoryInterface $repository;

    private int $guildId;

    private int $masterPlayerId;

    private int $memberPlayerId;

    protected function setUp(): void
    {
        parent::setUp();

        ApiSession::clearForTest();
        $this->app->forgetScopedInstances();

        $this->guildId = $this->insertGuild();
        $basePlayerId = $this->nonExistentId('sys_guild_member', 'system', 'sys_player_id') + 100000;
        $this->masterPlayerId = $basePlayerId;
        $this->memberPlayerId = $basePlayerId + 1;

        $this->insertMember($this->guildId, $this->masterPlayerId, GuildRole::MASTER);
        $this->insertMember($this->guildId, $this->memberPlayerId, GuildRole::MEMBER);

        $this->repository = app(GuildMemberRepositoryInterface::class);
    }

    #[Test]
    public function メンバーidで引くとdtoに詰め替えて返す(): void
    {
        $memberId = $this->memberRowId($this->memberPlayerId);

        $member = $this->repository->selectById($memberId);

        $this->assertNotNull($member);
        $this->assertSame($memberId, $member->getId());
        $this->assertSame($this->guildId, $member->getSysGuildId());
        $this->assertSame($this->memberPlayerId, $member->getSysPlayerId());
        $this->assertSame(GuildRole::MEMBER, $member->getRole());
        $this->assertSame('2026-03-15 12:00:00', $member->getJoinedAt());
    }

    #[Test]
    public function 存在しないメンバーidはnullで返る(): void
    {
        $this->assertNull($this->repository->selectById($this->nonExistentId('sys_guild_member')));
    }

    #[Test]
    public function ギルドとプレイヤーの組で引ける(): void
    {
        $member = $this->repository->selectByGuildAndPlayer($this->guildId, $this->masterPlayerId);

        $this->assertSame(GuildRole::MASTER, $member?->getRole());
        $this->assertNull($this->repository->selectByGuildAndPlayer($this->guildId, $this->memberPlayerId + 1));
        $this->assertNull($this->repository->selectByGuildAndPlayer($this->guildId + 1, $this->masterPlayerId), '別のギルドの組では引けない');
    }

    #[Test]
    public function ギルドとプレイヤーの組を行ロック付きで引ける(): void
    {
        $member = $this->repository->selectByGuildAndPlayerForUpdate($this->guildId, $this->memberPlayerId);

        $this->assertSame($this->memberPlayerId, $member?->getSysPlayerId());
        $this->assertNull($this->repository->selectByGuildAndPlayerForUpdate($this->guildId, $this->memberPlayerId + 1));
    }

    #[Test]
    public function プレイヤーの所属を引ける(): void
    {
        $member = $this->repository->selectByPlayerId($this->memberPlayerId);

        $this->assertSame($this->guildId, $member?->getSysGuildId());
        $this->assertNull($this->repository->selectByPlayerId($this->memberPlayerId + 1), 'どのギルドにも入っていない');
    }

    #[Test]
    public function プレイヤーの所属を行ロック付きで引ける(): void
    {
        $member = $this->repository->selectByPlayerIdForUpdate($this->masterPlayerId);

        $this->assertSame(GuildRole::MASTER, $member?->getRole());
        $this->assertNull($this->repository->selectByPlayerIdForUpdate($this->memberPlayerId + 1), '所属が無ければnull（プレイヤー行が無くても例外にしない）');
    }

    #[Test]
    public function ギルドのメンバーを全員返す(): void
    {
        $otherGuildId = $this->insertGuild();
        $this->insertMember($otherGuildId, $this->memberPlayerId + 1, GuildRole::MASTER);

        $members = $this->repository->selectByGuildId($this->guildId);

        $this->assertCount(2, $members);
        $roles = [];
        foreach ($members as $member) {
            $roles[$member->getSysPlayerId()] = $member->getRole();
        }
        $this->assertEqualsCanonicalizing(
            [$this->masterPlayerId => GuildRole::MASTER, $this->memberPlayerId => GuildRole::MEMBER],
            $roles
        );
        $this->assertSame([], $this->repository->selectByGuildId($this->nonExistentId('sys_guild')));
    }

    #[Test]
    public function メンバー数をギルドごとに数える(): void
    {
        $otherGuildId = $this->insertGuild();
        $this->insertMember($otherGuildId, $this->memberPlayerId + 1, GuildRole::MASTER);

        $this->assertSame(2, $this->repository->countByGuildId($this->guildId));
        $this->assertSame(1, $this->repository->countByGuildId($otherGuildId));
        $this->assertSame(0, $this->repository->countByGuildId($this->nonExistentId('sys_guild')));
    }

    #[Test]
    public function メンバー数を行ロック付きでも数えられる(): void
    {
        $this->assertSame(2, $this->repository->countByGuildIdForUpdate($this->guildId));
        $this->assertSame(0, $this->repository->countByGuildIdForUpdate($this->nonExistentId('sys_guild')));
    }

    #[Test]
    public function メンバーを追加するとdbに入り採番済みのidで返る(): void
    {
        $newPlayerId = $this->memberPlayerId + 10;

        $member = $this->repository->insert($this->guildId, $newPlayerId, GuildRole::SUB_MASTER);

        $this->assertGreaterThan(0, $member->getId());
        $this->assertSame($this->guildId, $member->getSysGuildId());
        $this->assertSame($newPlayerId, $member->getSysPlayerId());
        $this->assertSame(GuildRole::SUB_MASTER, $member->getRole());
        $this->assertDatabaseHas('sys_guild_member', [
            'id' => $member->getId(),
            'sys_guild_id' => $this->guildId,
            'sys_player_id' => $newPlayerId,
            'role' => GuildRole::SUB_MASTER,
        ], 'system');
        $this->assertSame(3, $this->repository->countByGuildId($this->guildId));
    }

    #[Test]
    public function 役職を変えるとdbに反映される(): void
    {
        $member = $this->repository->selectByGuildAndPlayer($this->guildId, $this->memberPlayerId);
        $this->assertNotNull($member);

        $updated = $this->repository->updateRole($member, GuildRole::SUB_MASTER);
        $this->flushQueue();

        $this->assertSame(GuildRole::SUB_MASTER, $updated->getRole());
        $this->assertSame($member->getId(), $updated->getId());
        $this->assertDatabaseHas('sys_guild_member', [
            'id' => $member->getId(),
            'role' => GuildRole::SUB_MASTER,
        ], 'system');
        $this->assertDatabaseHas('sys_guild_member', [
            'sys_player_id' => $this->masterPlayerId,
            'role' => GuildRole::MASTER,
        ], 'system');
    }

    #[Test]
    public function 存在しないメンバーの役職変更は例外になる(): void
    {
        $member = $this->repository->selectByGuildAndPlayer($this->guildId, $this->memberPlayerId);
        $this->assertNotNull($member);
        DB::connection('system')->table('sys_guild_member')->where('id', $member->getId())->delete();
        $this->app->forgetScopedInstances();
        $repository = app(GuildMemberRepositoryInterface::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Guild member not found');

        $repository->updateRole($member, GuildRole::SUB_MASTER);
    }

    #[Test]
    public function メンバーを削除すると指定した行だけ消える(): void
    {
        $member = $this->repository->selectByGuildAndPlayer($this->guildId, $this->memberPlayerId);
        $this->assertNotNull($member);

        $this->repository->delete($member);
        $this->flushQueue();

        $this->assertDatabaseMissing('sys_guild_member', ['id' => $member->getId()], 'system');
        $this->assertDatabaseHas('sys_guild_member', ['sys_player_id' => $this->masterPlayerId], 'system');
    }

    #[Test]
    public function 既に無いメンバーの削除は何もしない(): void
    {
        $member = $this->repository->selectByGuildAndPlayer($this->guildId, $this->memberPlayerId);
        $this->assertNotNull($member);
        DB::connection('system')->table('sys_guild_member')->where('id', $member->getId())->delete();
        $this->app->forgetScopedInstances();
        $repository = app(GuildMemberRepositoryInterface::class);

        $repository->delete($member);
        $this->flushQueue();

        $this->assertDatabaseHas('sys_guild_member', ['sys_player_id' => $this->masterPlayerId], 'system');
    }

    #[Test]
    public function プレイヤーの所属を全て削除しても他のプレイヤーは残る(): void
    {
        $this->repository->deleteByPlayerId($this->memberPlayerId);
        $this->flushQueue();

        $this->assertDatabaseMissing('sys_guild_member', ['sys_player_id' => $this->memberPlayerId], 'system');
        $this->assertDatabaseHas('sys_guild_member', ['sys_player_id' => $this->masterPlayerId], 'system');
        $this->assertSame(1, $this->repository->countByGuildId($this->guildId));
    }

    #[Test]
    public function 所属が無いプレイヤーの削除は何もしない(): void
    {
        $this->repository->deleteByPlayerId($this->memberPlayerId + 1);
        $this->flushQueue();

        $this->assertSame(2, $this->repository->countByGuildId($this->guildId));
    }

    private function insertGuild(): int
    {
        return (int) DB::connection('system')->table('sys_guild')->insertGetId([
            'name' => 'member-adapter-'.uniqid(),
            'description' => null,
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

    private function memberRowId(int $sysPlayerId): int
    {
        return (int) DB::connection('system')->table('sys_guild_member')
            ->where('sys_player_id', $sysPlayerId)->value('id');
    }
}
