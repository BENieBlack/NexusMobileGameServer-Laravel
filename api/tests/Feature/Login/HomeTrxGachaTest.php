<?php

namespace Tests\Feature\Login;

use App\Persistence\ApiSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Nexus\Core\UnitOfWork\Contracts\QueryManagerInterface;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * auth/login のガチャ（trx_gacha_list・daily_reset_at・日次リセットの永続化）
 *
 * - trx_gacha_list は開催中のガチャごとに 1 要素（mst_gacha_id の昇順）。行が無いガチャは既定値で、行は作らない
 * - daily_reset_at は DB の trx_gacha.daily_reset_at の値。行が 1 つも無いときは calcGameDayStart()
 * - 区切りを過ぎた既存の行は login で daily_reset_at（今日の区切り）・daily_draw_count（0）に更新する。同じ日の 2 回目は書かない
 * - 開催中の判定は draw と同じ（is_active と、イベント期間を優先した期間）
 */
class HomeTrxGachaTest extends TestCase
{
    use RefreshMultipleDatabases;

    private const NOW = '2026-03-15 10:25:00';

    protected function setUp(): void
    {
        parent::setUp();

        ClockUtility::setDayStartTime('00:00:00');
        ClockUtility::setNow(self::NOW);
        $this->cleanUpMaster();
    }

    protected function tearDown(): void
    {
        $this->cleanUpMaster();
        $this->refreshMstCache();
        ApiSession::clearForTest();
        ClockUtility::reset();
        ClockUtility::setDayStartTime('00:00:00');

        parent::tearDown();
    }

    #[Test]
    public function 行が無いガチャは既定値の要素で返し_行は作らない(): void
    {
        $this->insertGacha('g_b');
        $this->insertGacha('g_a');
        ['player' => $player, 'token' => $token] = $this->signUpPlayer();

        $response = $this->login($token);

        // mst_gacha_id の昇順
        $this->assertSame(['g_a', 'g_b'], array_column($response->json('trx_gacha_list'), 'mst_gacha_id'));
        $expectedStart = ClockUtility::calcGameDayStart()->toIso8601String();
        foreach ($response->json('trx_gacha_list') as $element) {
            $this->assertSame([
                'mst_gacha_id' => $element['mst_gacha_id'],
                'current_step' => 1,
                'daily_draw_count' => 0,
                'total_draw_count' => 0,
                'is_delete' => false,
            ], $element);
        }
        // 行が 1 つも無いので、トップレベルも区切り
        $this->assertSame($expectedStart, $response->json('daily_reset_at'));
        // 行は作らない
        $this->assertSame(0, $this->trxGachaQuery($player->getId())->count());
    }

    #[Test]
    public function 開催中のガチャが無ければ空の配列で_daily_reset_atは区切りになる(): void
    {
        ['token' => $token] = $this->signUpPlayer();

        $response = $this->login($token);

        $this->assertSame([], $response->json('trx_gacha_list'));
        $this->assertSame(ClockUtility::calcGameDayStart()->toIso8601String(), $response->json('daily_reset_at'));
    }

    #[Test]
    public function 行があるガチャはdbの値を返し_行が無いガチャは既定値を返す(): void
    {
        $this->insertGacha('g_a');
        $this->insertGacha('g_b');
        ['player' => $player, 'token' => $token] = $this->signUpPlayer();
        // 今日の区切り（00:00）以降の値なので、リセット対象ではない
        $this->insertTrxGacha($player->getId(), 'g_b', 3, 4, 9, '2026-03-15 10:00:00');

        $response = $this->login($token);

        /** @var array<string, array<string, mixed>> $list */
        $list = array_column($response->json('trx_gacha_list'), null, 'mst_gacha_id');
        $this->assertSame([
            'mst_gacha_id' => 'g_b',
            'current_step' => 3,
            'daily_draw_count' => 4,
            'total_draw_count' => 9,
            'is_delete' => false,
        ], $list['g_b']);
        $this->assertSame(1, $list['g_a']['current_step']);
        $this->assertSame(0, $list['g_a']['daily_draw_count']);
        // トップレベルは DB の値
        $this->assertSame(ClockUtility::parse('2026-03-15 10:00:00')->toIso8601String(), $response->json('daily_reset_at'));
        // 行の数は変わらない（g_a の行は作らない）
        $this->assertSame(1, $this->trxGachaQuery($player->getId())->count());
    }

    #[Test]
    public function トップレベルのdaily_reset_atは行の最大値を返す(): void
    {
        // 設計 api.md 3.1 節: draw が書いた行（now）と login が書いた行（区切り）が混ざっても、最大値を返す
        $this->insertGacha('g_a');
        $this->insertGacha('g_b');
        ['player' => $player, 'token' => $token] = $this->signUpPlayer();
        $start = ClockUtility::calcGameDayStart();
        // どちらも今日の区切り以降なので、login は更新しない
        $this->insertTrxGacha($player->getId(), 'g_a', 1, 0, 0, $start->copy()->addHours(3)->format('Y-m-d H:i:s'));
        $this->insertTrxGacha($player->getId(), 'g_b', 1, 0, 0, $start->copy()->addHours(10)->format('Y-m-d H:i:s'));

        $response = $this->login($token);

        $this->assertSame(
            ClockUtility::parse($start->copy()->addHours(10)->format('Y-m-d H:i:s'))->toIso8601String(),
            $response->json('daily_reset_at')
        );
    }

    #[Test]
    public function 区切りを過ぎた行はloginで今日の区切りと0に更新される(): void
    {
        $this->insertGacha('g_a');
        ['player' => $player, 'token' => $token] = $this->signUpPlayer();
        // 昨日の値（区切り 00:00 より前）
        $this->insertTrxGacha($player->getId(), 'g_a', 2, 5, 12, '2026-03-14 23:59:59');

        $response = $this->login($token);

        // 応答は更新後の値
        $element = $response->json('trx_gacha_list.0');
        $this->assertSame(0, $element['daily_draw_count']);
        $this->assertSame(ClockUtility::parse('2026-03-15 00:00:00')->toIso8601String(), $response->json('daily_reset_at'));

        // DB も更新されている。ほかの列は変えない
        $row = $this->trxGachaQuery($player->getId())->where('mst_gacha_id', 'g_a')->first();
        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row->daily_draw_count);
        $this->assertSame('2026-03-15 00:00:00', $row->daily_reset_at);
        $this->assertSame(2, (int) $row->current_step);
        $this->assertSame(12, (int) $row->total_draw_count);
    }

    #[Test]
    public function 同じ日の2回目のloginでは更新しない(): void
    {
        $this->insertGacha('g_a');
        ['player' => $player, 'token' => $token] = $this->signUpPlayer();
        $this->insertTrxGacha($player->getId(), 'g_a', 1, 5, 5, '2026-03-14 12:00:00');

        $this->login($token);
        $this->assertSame(0, (int) $this->trxGachaQuery($player->getId())->value('daily_draw_count'));

        // 更新したことが分かるよう updated_at を古い値に固定し、daily_draw_count も入れ直して 2 回目を呼ぶ
        $this->trxGachaQuery($player->getId())->update(['daily_draw_count' => 2, 'updated_at' => '2000-01-01 00:00:00']);

        $second = $this->login($token);

        $row = $this->trxGachaQuery($player->getId())->first();
        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row->daily_draw_count);
        $this->assertSame('2026-03-15 00:00:00', $row->daily_reset_at);
        $this->assertSame('2000-01-01 00:00:00', $row->updated_at);
        $this->assertSame(2, $second->json('trx_gacha_list.0.daily_draw_count'));
    }

    #[Test]
    public function 区切りちょうどの行は更新せず_区切りより前の行は更新する_day_start_timeを変えた場合(): void
    {
        ClockUtility::setDayStartTime('09:00:00');
        $this->insertGacha('g_a');
        $this->insertGacha('g_b');
        ['player' => $player, 'token' => $token] = $this->signUpPlayer();
        // 10:25 の区切りは当日 09:00。g_a はちょうど 09:00（更新しない）、g_b は 08:59:59（更新する）
        $this->insertTrxGacha($player->getId(), 'g_a', 1, 3, 3, '2026-03-15 09:00:00');
        $this->insertTrxGacha($player->getId(), 'g_b', 1, 3, 3, '2026-03-15 08:59:59');

        $response = $this->login($token);

        /** @var array<string, array<string, mixed>> $list */
        $list = array_column($response->json('trx_gacha_list'), null, 'mst_gacha_id');
        $this->assertSame(3, $list['g_a']['daily_draw_count']);
        $this->assertSame(0, $list['g_b']['daily_draw_count']);
        $this->assertSame('2026-03-15 09:00:00', $this->trxGachaQuery($player->getId())->where('mst_gacha_id', 'g_b')->value('daily_reset_at'));
    }

    #[Test]
    public function 行が無いときのdaily_reset_atは_day_start_timeと区切りの前後に追随する(): void
    {
        ClockUtility::setDayStartTime('09:00:00');
        ['player' => $player, 'token' => $token] = $this->signUpPlayer();

        // 区切りの後（10:25）は当日 09:00
        $this->assertSame(
            ClockUtility::parse('2026-03-15 09:00:00')->toIso8601String(),
            $this->login($token)->json('daily_reset_at')
        );

        // 区切りの前（08:59）は前日 09:00
        ClockUtility::setNow('2026-03-15 08:59:00');
        $token = $this->reissueAccessToken($player->getId());
        $this->assertSame(
            ClockUtility::parse('2026-03-14 09:00:00')->toIso8601String(),
            $this->login($token)->json('daily_reset_at')
        );
    }

    #[Test]
    public function is_activeが偽のガチャと期間外のガチャは出ない(): void
    {
        $this->insertGacha('g_open');
        $this->insertGacha('g_inactive', isActive: false);
        $this->insertGacha('g_before', startAt: '2026-03-15 10:25:01');
        $this->insertGacha('g_ended', endAt: '2026-03-15 10:24:59');
        // 境界: start_at ちょうど・end_at ちょうどは開催中
        $this->insertGacha('g_start_edge', startAt: self::NOW);
        $this->insertGacha('g_end_edge', endAt: self::NOW);
        ['token' => $token] = $this->signUpPlayer();

        $response = $this->login($token);

        $this->assertSame(['g_end_edge', 'g_open', 'g_start_edge'], array_column($response->json('trx_gacha_list'), 'mst_gacha_id'));
    }

    #[Test]
    public function イベント期間があれば_ガチャ自身の期間より優先する(): void
    {
        // 自身の期間は終了済みだが、イベント期間は開催中 -> 出る
        $this->insertGacha('g_event_open', startAt: '2026-01-01 00:00:00', endAt: '2026-02-01 00:00:00');
        // 自身の期間は開催中だが、イベント期間は終了済み -> 出ない
        $this->insertGacha('g_event_ended', startAt: '2026-01-01 00:00:00', endAt: '2026-12-31 00:00:00');
        $this->insertEvent('ev_open', '2026-03-01 00:00:00', '2026-04-01 00:00:00', 'g_event_open');
        $this->insertEvent('ev_ended', '2026-02-01 00:00:00', '2026-03-01 00:00:00', 'g_event_ended');
        ['token' => $token] = $this->signUpPlayer();

        $response = $this->login($token);

        $this->assertSame(['g_event_open'], array_column($response->json('trx_gacha_list'), 'mst_gacha_id'));
    }

    /**
     * @return TestResponse<Response>
     */
    private function login(string $token): TestResponse
    {
        // 同一プロセスで前のリクエストのセッション・未保存の更新を持ち越さない
        ApiSession::clearForTest();
        app(QueryManagerInterface::class)->clear();

        $response = $this->withHeaders($this->authHeaders($token))->postJson('/api/auth/login');
        $response->assertOk();

        return $response;
    }

    private function trxGachaQuery(int $sysPlayerId): Builder
    {
        return DB::connection($this->playerConnection($sysPlayerId))->table('trx_gacha')
            ->where('sys_player_id', $sysPlayerId);
    }

    private function insertTrxGacha(int $sysPlayerId, string $mstGachaId, int $step, int $daily, int $total, string $dailyResetAt): void
    {
        DB::connection($this->playerConnection($sysPlayerId))->table('trx_gacha')->insert([
            'sys_player_id' => $sysPlayerId,
            'mst_gacha_id' => $mstGachaId,
            'current_step' => $step,
            'daily_draw_count' => $daily,
            'daily_reset_at' => $dailyResetAt,
            'total_draw_count' => $total,
            'total_reset_at' => $dailyResetAt,
            'is_delete' => false,
        ]);
    }

    private function insertGacha(string $id, bool $isActive = true, ?string $startAt = null, ?string $endAt = null): void
    {
        DB::connection('master')->table('mst_gacha')->insert([
            'id' => $id,
            'deploy_key' => 2026010101,
            'sort_desc' => 1,
            'is_active' => $isActive,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'daily_limit' => 0,
            'has_step_up' => false,
        ]);
        $this->refreshMstCache();
    }

    private function insertEvent(string $eventId, string $startAt, string $endAt, string $mstGachaId): void
    {
        DB::connection('master')->table('mst_event')->insert([
            'id' => $eventId,
            'deploy_key' => 2026010101,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'exchange_end_at' => $endAt,
            'sort_order' => 1,
        ]);
        DB::connection('master')->table('mst_event_content')->insert([
            'id' => "{$eventId}:gacha:{$mstGachaId}",
            'deploy_key' => 2026010101,
            'mst_event_id' => $eventId,
            'content_type' => 'gacha',
            'content_mst_id' => $mstGachaId,
            'sort_order' => 1,
        ]);
        $this->refreshMstCache();
    }

    private function cleanUpMaster(): void
    {
        DB::connection('master')->table('mst_event_content')->delete();
        DB::connection('master')->table('mst_event')->delete();
        DB::connection('master')->table('mst_gacha')->delete();
        $this->refreshMstCache();
    }
}
