<?php

namespace Tests\Feature\Information;

use App\Models\System\SysInformation;
use App\Repositories\System\SysInformationRepository;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * sys_information を実際に読めないとき（実 DB の例外）の login。設計: docs/design/information/api.md 2.3 節・sequence.md 1 節
 *
 * 読み取りの失敗の直後に、同じ system 接続で executeWithTransaction がトランザクションを開始・コミットできること
 * （N12 の未確認）を確かめるため、テスト全体をトランザクションで包まない（包むと、login のトランザクションは
 * 外側のトランザクションの入れ子になり、失敗後の beginTransaction を試せない）。
 * テーブルを消す DDL は暗黙コミットで他のテストを壊しうるので、存在しないテーブルを読む Repository に差し替えて、
 * MySQL の「テーブルが無い」例外を実際に起こす。
 */
class InformationLoginFailureTest extends TestCase
{
    use InformationTestHelpers;
    use RefreshMultipleDatabases;

    private string $token;

    private int $sysPlayerId;

    public function beginDatabaseTransaction(): void
    {
        // login が自前でトランザクションを張るため自動で包まない（signUpPlayer のプレイヤーは tearDown が消す）
    }

    protected function setUp(): void
    {
        parent::setUp();

        // トークンは発行時刻（nbf）以降でしか通らない。ユーザー登録より前に時刻を決める
        ClockUtility::setNow(self::NOW);
        ['player' => $player, 'token' => $this->token] = $this->signUpPlayer();
        $this->sysPlayerId = $player->id;

        $this->app->bind(SysInformationRepository::class, MissingTableSysInformationRepository::class);
    }

    #[Test]
    public function テーブルを読めないとき_loginは成功し_その後のトランザクションも通る(): void
    {
        DB::connection('system')->table('sys_player')->where('id', $this->sysPlayerId)->update(['last_login_at' => null]);
        $this->assertSame(0, DB::connection('system')->transactionLevel());
        $errors = [];
        $this->app['events']->listen(MessageLogged::class, function (MessageLogged $event) use (&$errors): void {
            if ($event->level === 'error' && str_contains($event->message, 'お知らせの取得に失敗')) {
                $errors[] = (string) ($event->context['error'] ?? '');
            }
        });

        $response = $this->withHeaders($this->authHeaders($this->token))->postJson('/api/auth/login');

        $response->assertOk();
        $this->assertSame([], $response->json('information_list'));
        $this->assertArrayHasKey('login_bonus_list', $response->json());
        // 失敗の直後に、同じ system 接続でトランザクションが開始・コミットされ、last_login_at が書かれた
        $this->assertSame(
            self::NOW,
            (string) DB::connection('system')->table('sys_player')->where('id', $this->sysPlayerId)->value('last_login_at'),
        );
        // トランザクションの深さが 0 に戻っている
        $this->assertSame(0, DB::connection('system')->transactionLevel());
        // MySQL の実際の例外（テーブルが無い）が握りつぶされた
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('sys_information_missing_for_test', $errors[0]);
        $this->assertStringContainsString('exist', $errors[0]);
    }

    #[Test]
    public function テーブルを読めないとき_information_listは500になる(): void
    {
        $this->withHeaders($this->authHeaders($this->token))->postJson('/api/information/list')->assertStatus(500);

        $this->assertSame(0, DB::connection('system')->transactionLevel());
    }
}

/** 存在しないテーブルを指すモデル（テスト専用） */
class MissingTableSysInformation extends SysInformation
{
    protected $table = 'sys_information_missing_for_test';
}

/** 存在しないテーブルを読む Repository（テスト専用） */
class MissingTableSysInformationRepository extends SysInformationRepository
{
    protected string $modelClass = MissingTableSysInformation::class;
}
