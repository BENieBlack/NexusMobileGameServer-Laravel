<?php

namespace Tests\Feature\Guild;

use App\Exceptions\GameErrorCode;
use App\Models\System\SysGuildApply;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * ギルド加入申請の承認・却下の排他（行ロック）を検証する
 *
 * 同時実行そのものはテストで再現できないので、次の 2 点で守りを固定する。
 *  - ロックが SELECT ... FOR UPDATE として発行されること（SQL を検査）
 *  - ロックの後の判定（満員・二重所属・承認済み／却下済み）が、最新の値で効くこと
 */
class GuildApplyLockTest extends TestCase
{
    use RefreshMultipleDatabases;

    #[Test]
    public function test_accept_locks_apply_guild_members_and_applicant_in_order(): void
    {
        ['token' => $masterToken] = $this->signUpPlayer();
        ['player' => $applicant, 'token' => $applicantToken] = $this->signUpPlayer();
        $guildId = $this->createGuild($masterToken);
        $this->sendApply($applicantToken, $guildId);
        $apply = SysGuildApply::where('sys_player_id', $applicant->id)->firstOrFail();

        $locks = $this->collectLockTables(function () use ($masterToken, $apply): void {
            $this->acceptApply($masterToken, $apply->id)->assertOk();
        });

        // 申請 → ギルド → 承認者のメンバー行 → メンバー数 → 申請者のプレイヤー行 → 申請者の所属、の順
        // （順序を固定してデッドロックを避ける。architecture.md 7節）
        $this->assertSame(
            ['sys_guild_apply', 'sys_guild', 'sys_guild_member', 'sys_guild_member', 'sys_player', 'sys_guild_member'],
            $locks
        );
    }

    #[Test]
    public function test_leave_locks_applies_guild_then_player_in_the_same_direction_as_accept(): void
    {
        ['token' => $masterToken] = $this->signUpPlayer();
        ['player' => $member, 'token' => $memberToken] = $this->signUpPlayer();
        $guildId = $this->createGuild($masterToken);
        $this->sendApply($memberToken, $guildId);
        $apply = SysGuildApply::where('sys_player_id', $member->id)->firstOrFail();
        $this->acceptApply($masterToken, $apply->id)->assertOk();

        $locks = $this->collectLockTables(function () use ($memberToken): void {
            $this->withHeaders($this->authHeaders($memberToken))->postJson('/api/guild/leave')->assertOk();
        });

        // 申請（本人の全申請）→ ギルド → 本人のプレイヤー行 → 本人のメンバー行。
        // 承認の「申請 → ギルド → … → 申請者のプレイヤー行」と逆順にならない
        $this->assertSame(
            ['sys_guild_apply', 'sys_guild', 'sys_player', 'sys_guild_member'],
            $locks
        );
        $this->assertDatabaseMissing('sys_guild_member', ['sys_player_id' => $member->id], 'system');
        $this->assertDatabaseMissing('sys_guild_apply', ['sys_player_id' => $member->id], 'system');
    }

    #[Test]
    public function test_leave_by_a_non_member_and_by_the_master_are_business_errors(): void
    {
        ['token' => $masterToken] = $this->signUpPlayer();
        ['token' => $outsiderToken] = $this->signUpPlayer();
        $this->createGuild($masterToken);

        $outsider = $this->withHeaders($this->authHeaders($outsiderToken))->postJson('/api/guild/leave');
        $this->assertSame(GameErrorCode::PLAYER_NOT_IN_GUILD, $outsider->json('error_code'));

        $master = $this->withHeaders($this->authHeaders($masterToken))->postJson('/api/guild/leave');
        $this->assertSame(GameErrorCode::GUILD_MASTER_CANNOT_LEAVE, $master->json('error_code'));
    }

    #[Test]
    public function test_accept_by_a_demoted_or_departed_approver_fails(): void
    {
        // 承認者の役職はロック付きの読み（current read）で判定する。
        // 降格済み・脱退済みの承認者では、承認が失敗して申請者は加入しない
        ['player' => $master, 'token' => $masterToken] = $this->signUpPlayer();
        ['player' => $applicant, 'token' => $applicantToken] = $this->signUpPlayer();
        $guildId = $this->createGuild($masterToken);
        $this->sendApply($applicantToken, $guildId);
        $apply = SysGuildApply::where('sys_player_id', $applicant->id)->firstOrFail();

        $members = DB::connection('system')->table('sys_guild_member')->where('sys_player_id', $master->id);
        $members->update(['role' => 'member']);
        $demoted = $this->acceptApply($masterToken, $apply->id);
        $this->assertSame(GameErrorCode::GUILD_PERMISSION_DENIED, $demoted->json('error_code'));

        DB::connection('system')->table('sys_guild_member')->where('sys_player_id', $master->id)->delete();
        $departed = $this->acceptApply($masterToken, $apply->id);
        $this->assertSame(GameErrorCode::GUILD_MEMBER_NOT_FOUND, $departed->json('error_code'));

        $this->assertDatabaseMissing('sys_guild_member', ['sys_player_id' => $applicant->id], 'system');
        $this->assertDatabaseHas('sys_guild_apply', ['id' => $apply->id, 'status' => 'applied'], 'system');
    }

    #[Test]
    public function test_database_rejects_a_player_belonging_to_two_guilds(): void
    {
        // 一人一ギルドを DB の unique(sys_player_id) が最後に守る
        ['player' => $master, 'token' => $masterToken] = $this->signUpPlayer();
        $this->createGuild($masterToken);
        $otherGuildId = (int) DB::connection('system')->table('sys_guild')->insertGetId([
            'name' => 'Other '.uniqid(),
            'description' => 'x',
        ]);

        $this->expectException(QueryException::class);

        DB::connection('system')->table('sys_guild_member')->insert([
            'sys_guild_id' => $otherGuildId,
            'sys_player_id' => $master->id,
            'role' => 'member',
            'joined_at' => date('Y-m-d H:i:s'),
        ]);
    }

    #[Test]
    public function test_create_locks_creator_player_row_before_checking_membership(): void
    {
        ['token' => $masterToken] = $this->signUpPlayer();

        $locks = $this->collectLockTables(function () use ($masterToken): void {
            $this->createGuild($masterToken);
        });

        $this->assertSame(['sys_player', 'sys_guild_member'], $locks);

        // 所属済みの人は作れない（最新の所属を見て止まる）
        $response = $this->withHeaders($this->authHeaders($masterToken))
            ->postJson('/api/guild/create', ['name' => 'Guild '.uniqid(), 'description' => 'x']);
        $this->assertSame(GameErrorCode::PLAYER_ALREADY_IN_GUILD, $response->json('error_code'));
    }

    #[Test]
    public function test_reject_locks_only_the_apply_row(): void
    {
        ['token' => $masterToken] = $this->signUpPlayer();
        ['player' => $applicant, 'token' => $applicantToken] = $this->signUpPlayer();
        $guildId = $this->createGuild($masterToken);
        $this->sendApply($applicantToken, $guildId);
        $apply = SysGuildApply::where('sys_player_id', $applicant->id)->firstOrFail();

        $locks = $this->collectLockTables(function () use ($masterToken, $apply): void {
            $this->rejectApply($masterToken, $apply->id)->assertOk();
        });

        $this->assertSame(['sys_guild_apply'], $locks);
    }

    #[Test]
    public function test_accept_fails_with_guild_full_after_reaching_the_limit(): void
    {
        // 上限 2 人（マスター + 1 人）。1 人目は入れるが、2 人目は満員
        ['token' => $masterToken] = $this->signUpPlayer();
        ['player' => $first, 'token' => $firstToken] = $this->signUpPlayer();
        ['player' => $second, 'token' => $secondToken] = $this->signUpPlayer();
        $guildId = $this->createGuild($masterToken);
        DB::connection('system')->table('sys_guild')->where('id', $guildId)->update(['max_members' => 2]);

        $this->sendApply($firstToken, $guildId);
        $this->sendApply($secondToken, $guildId);
        $firstApply = SysGuildApply::where('sys_player_id', $first->id)->firstOrFail();
        $secondApply = SysGuildApply::where('sys_player_id', $second->id)->firstOrFail();

        $this->acceptApply($masterToken, $firstApply->id)->assertOk();
        $response = $this->acceptApply($masterToken, $secondApply->id);

        $this->assertSame(GameErrorCode::GUILD_FULL, $response->json('error_code'));
        $this->assertDatabaseMissing('sys_guild_member', [
            'sys_guild_id' => $guildId,
            'sys_player_id' => $second->id,
        ], 'system');
        $this->assertDatabaseHas('sys_guild_apply', [
            'id' => $secondApply->id,
            'status' => 'applied',
        ], 'system');
    }

    #[Test]
    public function test_reject_after_accept_is_a_business_error(): void
    {
        ['token' => $masterToken] = $this->signUpPlayer();
        ['player' => $applicant, 'token' => $applicantToken] = $this->signUpPlayer();
        $guildId = $this->createGuild($masterToken);
        $this->sendApply($applicantToken, $guildId);
        $apply = SysGuildApply::where('sys_player_id', $applicant->id)->firstOrFail();

        $this->acceptApply($masterToken, $apply->id)->assertOk();
        $response = $this->rejectApply($masterToken, $apply->id);

        $this->assertSame(GameErrorCode::GUILD_INVALID_STATUS, $response->json('error_code'));
        $this->assertDatabaseHas('sys_guild_apply', ['id' => $apply->id, 'status' => 'accepted'], 'system');
        $this->assertDatabaseHas('sys_guild_member', [
            'sys_guild_id' => $guildId,
            'sys_player_id' => $applicant->id,
        ], 'system');
    }

    #[Test]
    public function test_accept_after_reject_is_a_business_error(): void
    {
        ['token' => $masterToken] = $this->signUpPlayer();
        ['player' => $applicant, 'token' => $applicantToken] = $this->signUpPlayer();
        $guildId = $this->createGuild($masterToken);
        $this->sendApply($applicantToken, $guildId);
        $apply = SysGuildApply::where('sys_player_id', $applicant->id)->firstOrFail();

        $this->rejectApply($masterToken, $apply->id)->assertOk();
        $response = $this->acceptApply($masterToken, $apply->id);

        $this->assertSame(GameErrorCode::GUILD_INVALID_STATUS, $response->json('error_code'));
        $this->assertDatabaseHas('sys_guild_apply', ['id' => $apply->id, 'status' => 'rejected'], 'system');
        $this->assertDatabaseMissing('sys_guild_member', [
            'sys_guild_id' => $guildId,
            'sys_player_id' => $applicant->id,
        ], 'system');
    }

    #[Test]
    public function test_accept_rechecks_applicant_membership_under_lock(): void
    {
        // 申請後に別ギルドへ入った人を、ロックを取った後の再確認で止める
        ['token' => $masterTokenA] = $this->signUpPlayer();
        ['token' => $masterTokenB] = $this->signUpPlayer();
        ['player' => $applicant, 'token' => $applicantToken] = $this->signUpPlayer();
        $guildIdA = $this->createGuild($masterTokenA);
        $guildIdB = $this->createGuild($masterTokenB);
        $this->sendApply($applicantToken, $guildIdA);
        $this->sendApply($applicantToken, $guildIdB);
        $applyA = SysGuildApply::where('sys_player_id', $applicant->id)->where('sys_guild_id', $guildIdA)->firstOrFail();
        $applyB = SysGuildApply::where('sys_player_id', $applicant->id)->where('sys_guild_id', $guildIdB)->firstOrFail();

        $this->acceptApply($masterTokenA, $applyA->id)->assertOk();

        $response = null;
        $locks = $this->collectLockTables(function () use ($masterTokenB, $applyB, &$response): void {
            $response = $this->acceptApply($masterTokenB, $applyB->id);
        });

        $this->assertSame(GameErrorCode::PLAYER_ALREADY_IN_GUILD, $response?->json('error_code'));
        // 二重所属の確認は、申請者のプレイヤー行をロックしてから行っている
        $this->assertContains('sys_player', $locks);
        $this->assertDatabaseMissing('sys_guild_member', [
            'sys_guild_id' => $guildIdB,
            'sys_player_id' => $applicant->id,
        ], 'system');
    }

    /**
     * 処理中に発行された FOR UPDATE 付きの SELECT の、対象テーブルを発行順に返す
     *
     * @return list<string>
     */
    private function collectLockTables(\Closure $callback): array
    {
        $tables = [];
        DB::listen(function ($query) use (&$tables): void {
            if (preg_match('/^\s*select\b.*\bfrom\s+[`"]?(\w+)[`"]?.*\bfor update\s*$/is', $query->sql, $m) === 1) {
                $tables[] = $m[1];
            }
        });

        $callback();

        return $tables;
    }

    private function acceptApply(string $token, int $applyId): TestResponse
    {
        return $this->withHeaders($this->authHeaders($token))
            ->postJson('/api/guild/apply/accept', ['sys_guild_apply_id' => $applyId]);
    }

    private function rejectApply(string $token, int $applyId): TestResponse
    {
        return $this->withHeaders($this->authHeaders($token))
            ->postJson('/api/guild/apply/reject', ['sys_guild_apply_id' => $applyId]);
    }

    private function createGuild(string $token): int
    {
        $response = $this->withHeaders($this->authHeaders($token))
            ->postJson('/api/guild/create', [
                'name' => 'Guild '.uniqid(),
                'description' => 'apply lock test',
            ]);
        $response->assertOk();

        return (int) $response->json('sys_guild_id');
    }

    private function sendApply(string $token, int $guildId): void
    {
        $this->withHeaders($this->authHeaders($token))
            ->postJson('/api/guild/apply/send', ['sys_guild_id' => $guildId])
            ->assertOk();
    }
}
