<?php

namespace Tests\Feature\Information;

use App\Domain\Information\Constants\InformationCategory;
use App\Domain\Information\Contracts\InformationListInterface;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * POST /api/auth/login の応答の information_list のテスト（設計: docs/design/information/api.md 2.3・5 節、sequence.md 1 節）
 */
class InformationLoginTest extends TestCase
{
    use InformationTestHelpers;
    use RefreshMultipleDatabases;

    private string $token;

    private int $sysPlayerId;

    protected function setUp(): void
    {
        parent::setUp();

        // トークンは発行時刻（nbf）以降でしか通らない。ユーザー登録より前に時刻を決める
        ClockUtility::setNow(self::NOW);
        ['player' => $player, 'token' => $this->token] = $this->signUpPlayer();
        $this->sysPlayerId = $player->id;
        $this->clearInformation();
    }

    /**
     * @return array<string, mixed>
     */
    private function login(): array
    {
        $response = $this->withHeaders($this->authHeaders($this->token))->postJson('/api/auth/login');
        $response->assertOk();

        return $response->json();
    }

    #[Test]
    public function loginの応答にinformation_listが載り_listと同じ内容と並びになる(): void
    {
        $this->insertInformation('メンテナンス', InformationCategory::MAINTENANCE, 100, '2026-12-01 00:00:00', '2026-12-12 00:00:00', '/information/a.html');
        $this->insertInformation('イベント 1', InformationCategory::EVENT, 10, '2026-11-20 03:00:00');
        $this->insertInformation('イベント 2', InformationCategory::EVENT, 10, '2026-11-25 03:00:00');
        $this->insertInformation('公開前', InformationCategory::EVENT, 99, '2099-01-01 00:00:00');

        $login = $this->login();
        $list = $this->withHeaders($this->authHeaders($this->token))->postJson('/api/information/list');

        $this->assertSame(['メンテナンス', 'イベント 2', 'イベント 1'], $this->titles($login['information_list']));
        $this->assertSame($list->json('information_list'), $login['information_list']);
        // 先頭の 1 件の形（api.md 3 節）
        $this->assertSame(
            ['sys_information_id', 'title', 'category', 'url', 'display_order', 'start_at', 'end_at'],
            array_keys($login['information_list'][0]),
        );
    }

    #[Test]
    public function 公開中が0件でもloginは成功し_information_listは空の配列(): void
    {
        $response = $this->withHeaders($this->authHeaders($this->token))->postJson('/api/auth/login');

        $response->assertOk();
        $this->assertSame([], $response->json('information_list'));
        $this->assertStringContainsString('"information_list":[]', $response->getContent());
    }

    #[Test]
    public function 既存のキーは変わらない(): void
    {
        $login = $this->login();

        foreach ([
            'sys_player', 'trx_unit_list', 'trx_item_list', 'trx_wallet_list', 'trx_diamond', 'trx_equipment_list',
            'trx_stamina_list', 'login_bonus_list', 'login_bonus_calendar', 'vip_login_bonus_calendar',
        ] as $key) {
            $this->assertArrayHasKey($key, $login, "login の応答に $key が無い");
        }
        // information_list は vip_login_bonus_calendar の次（末尾）
        $this->assertSame('information_list', array_key_last($login));
    }

    #[Test]
    public function お知らせの読み取りが例外のとき_loginは成功し_information_listは空でエラーログが出る(): void
    {
        $this->app->bind(InformationListInterface::class, fn () => new class implements InformationListInterface
        {
            public function findPublishedList(string $now): array
            {
                throw new \RuntimeException('お知らせの読み取りの失敗（テスト）');
            }
        });
        $logs = [];
        $this->app['events']->listen(MessageLogged::class, function (MessageLogged $event) use (&$logs): void {
            $logs[] = $event;
        });
        DB::connection('system')->table('sys_player')->where('id', $this->sysPlayerId)->update(['last_login_at' => null]);

        $login = $this->login();

        // login は成功し、他のキーは通常どおり
        $this->assertSame([], $login['information_list']);
        $this->assertArrayHasKey('login_bonus_list', $login);
        $this->assertArrayHasKey('trx_item_list', $login);
        // last_login_at が更新された（トランザクションが巻き戻らない）
        $this->assertSame(
            self::NOW,
            (string) DB::connection('system')->table('sys_player')->where('id', $this->sysPlayerId)->value('last_login_at'),
        );
        // Log::error が文脈つきで出る
        $errors = array_values(array_filter($logs, fn (MessageLogged $e) => $e->level === 'error' && str_contains($e->message, 'お知らせの取得に失敗')));
        $this->assertCount(1, $errors);
        $this->assertSame($this->sysPlayerId, $errors[0]->context['sys_player_id']);
        $this->assertSame('お知らせの読み取りの失敗（テスト）', $errors[0]->context['error']);
        foreach (['file', 'line', 'trace'] as $key) {
            $this->assertArrayHasKey($key, $errors[0]->context);
        }
    }

    #[Test]
    public function 同じ例外でも_information_listは握りつぶさず500になる(): void
    {
        $this->app->bind(InformationListInterface::class, fn () => new class implements InformationListInterface
        {
            public function findPublishedList(string $now): array
            {
                throw new \RuntimeException('お知らせの読み取りの失敗（テスト）');
            }
        });

        $this->withHeaders($this->authHeaders($this->token))->postJson('/api/information/list')->assertStatus(500);
    }
}
