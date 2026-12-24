<?php

namespace Tests\Feature\Gacha;

use App\Exceptions\GameErrorCode;
use App\Models\Master\MstGacha;
use App\Models\Master\MstGachaCost;
use App\Models\Master\MstGachaPrize;
use App\Models\Master\MstGachaRarityRate;
use App\Models\Master\MstGachaStep;
use App\Models\Master\MstGachaStepBonus;
use App\Models\Master\MstGachaStepBonusContent;
use App\Models\Master\MstItem;
use App\Models\Shard\TrxEquipment;
use App\Models\Shard\TrxItem;
use App\Models\Shard\TrxUnit;
use App\Models\System\SysPlayer;
use App\Models\System\SysPlayerDevice;
use App\Models\System\SysPlayerToken;
use App\Persistence\ApiSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Nexus\Core\UnitOfWork\Contracts\QueryManagerInterface;
use Nexus\Core\Utilities\ClockUtility;
use NexusAuth\Services\TokenService;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * GachaDrawTest
 *
 * ガチャ実行API (/api/gacha/draw) の統合テスト
 * 全てのコンテンツタイプ (item, unit, equipment) の排出をテスト
 */
class GachaDrawTest extends TestCase
{
    use RefreshMultipleDatabases;

    private int $testPlayerId;

    private string $testAccessToken;

    private string $testGachaId = 'test_gacha_all_contents';

    protected function setUp(): void
    {
        parent::setUp();

        ClockUtility::initialize();

        // テストプレイヤーとトークンを作成
        $this->createTestPlayer();

        // ガチャマスターデータを作成
        $this->createGachaMasterData();

        // Masterリポジトリのキャッシュをクリアして、新しく作成したデータを読み込ませる
        $this->refreshMstCache();
    }

    /**
     * テストプレイヤーとアクセストークンを作成
     */
    private function createTestPlayer(): void
    {
        // プレイヤー作成
        $player = SysPlayer::create([
            'uuid' => 'test-player-uuid-gacha',
            'my_id' => 'TEST1234',
            'name' => 'Test Player',
        ]);
        $this->testPlayerId = $player->id;

        // デバイス作成
        $device = SysPlayerDevice::create([
            'sys_player_id' => $player->id,
            'uuid' => 'test-device-uuid-gacha',
            'device_info' => ['os' => 'iOS', 'model' => 'iPhone 15'],
        ]);

        // トークン作成（JWTを生成）
        $tokenService = app(TokenService::class);
        $accessToken = $tokenService->generateAccessToken($player, $device);
        $this->testAccessToken = $accessToken;

        // リフレッシュトークンも保存
        SysPlayerToken::create([
            'sys_player_id' => $player->id,
            'sys_player_device_id' => $device->id,
            'refresh_token_hash' => hash('sha256', 'test-refresh-token-gacha'),
            'expires_at' => ClockUtility::now()->addDays(30),
        ]);

        // ApiSessionにプレイヤーIDを設定
        $this->useSessionPlayer($this->testPlayerId);

        // 初期の無償ダイヤを付与（ガチャコスト用）。無償ダイヤは trx_item の free_diamond
        $this->seedFreeDiamond($this->testPlayerId, 1000);
    }

    /**
     * ガチャマスターデータを作成
     */
    private function createGachaMasterData(): void
    {
        // ガチャマスター
        MstGacha::create([
            'id' => $this->testGachaId,
            'deploy_key' => 2026010101,
            'sort_desc' => 100,
            'is_active' => true,
            'start_at' => ClockUtility::now()->subDay(),
            'end_at' => ClockUtility::now()->addDay(),
            'daily_limit' => 0, // 無制限
            'has_step_up' => false,
        ]);

        // ガチャコスト（ダイヤモンド100個）
        MstGachaCost::create([
            'id' => $this->testGachaId.'_cost_1',
            'deploy_key' => 2026010101,
            'mst_gacha_id' => $this->testGachaId,
            'draw_count' => 1,
            'cost_type' => 'diamond',
            'cost_mst_id' => 'diamond',
            'cost_amount' => 100,
        ]);

        // ガチャコスト（10連: ダイヤモンド900個）
        MstGachaCost::create([
            'id' => $this->testGachaId.'_cost_10',
            'deploy_key' => 2026010101,
            'mst_gacha_id' => $this->testGachaId,
            'draw_count' => 10,
            'cost_type' => 'diamond',
            'cost_mst_id' => 'diamond',
            'cost_amount' => 900,
        ]);

        // ガチャステップ（通常ガチャ）
        MstGachaStep::create([
            'deploy_key' => 2026010101,
            'id' => $this->testGachaId.'_step_1',
            'mst_gacha_id' => $this->testGachaId,
            'step_number' => 1,
            'draw_count' => 1,
            'is_loop_start' => true,
            'is_active' => true,
        ]);

        // レアリティ排出率（rarity 3: 70%, rarity 4: 30%）
        MstGachaRarityRate::create([
            'id' => $this->testGachaId.'_rate_r3',
            'deploy_key' => 2026010101,
            'mst_gacha_id' => $this->testGachaId,
            'rarity' => 3,
            'rate' => 7000, // 70%
        ]);

        MstGachaRarityRate::create([
            'id' => $this->testGachaId.'_rate_r4',
            'deploy_key' => 2026010101,
            'mst_gacha_id' => $this->testGachaId,
            'rarity' => 4,
            'rate' => 3000, // 30%
        ]);

        // ガチャプール（各コンテンツタイプ）
        $this->createGachaPools();

        // マスターアイテムを作成
        $this->createMasterItems();
    }

    /**
     * ガチャプールを作成（全コンテンツタイプ）
     */
    private function createGachaPools(): void
    {
        // Item (rarity 3)
        MstGachaPrize::create([
            'deploy_key' => 2026010101,
            'id' => $this->testGachaId.'_prize_item_r3',
            'mst_gacha_id' => $this->testGachaId,
            'rarity' => 3,
            'content_type' => 'item',
            'content_mst_id' => 'test_item_gold',
            'amount' => 100,
            'weight' => 100,
            'is_active' => true,
        ]);

        // Item (rarity 4) - 追加
        MstGachaPrize::create([
            'deploy_key' => 2026010101,
            'id' => $this->testGachaId.'_prize_item_r4',
            'mst_gacha_id' => $this->testGachaId,
            'rarity' => 4,
            'content_type' => 'item',
            'content_mst_id' => 'test_item_diamond',
            'amount' => 50,
            'weight' => 100,
            'is_active' => true,
        ]);

        // Unit (rarity 3) - 追加
        MstGachaPrize::create([
            'deploy_key' => 2026010101,
            'id' => $this->testGachaId.'_prize_unit_r3',
            'mst_gacha_id' => $this->testGachaId,
            'rarity' => 3,
            'content_type' => 'unit',
            'content_mst_id' => 'test_unit_soldier',
            'amount' => 1,
            'weight' => 100,
            'is_active' => true,
        ]);

        // Unit (rarity 4)
        MstGachaPrize::create([
            'deploy_key' => 2026010101,
            'id' => $this->testGachaId.'_prize_unit_r4',
            'mst_gacha_id' => $this->testGachaId,
            'rarity' => 4,
            'content_type' => 'unit',
            'content_mst_id' => 'test_unit_hero',
            'amount' => 1,
            'weight' => 100,
            'is_active' => true,
        ]);

        // Equipment (rarity 3) - 追加
        MstGachaPrize::create([
            'deploy_key' => 2026010101,
            'id' => $this->testGachaId.'_prize_equipment_r3',
            'mst_gacha_id' => $this->testGachaId,
            'rarity' => 3,
            'content_type' => 'equipment',
            'content_mst_id' => 'test_equipment_dagger',
            'amount' => 1,
            'weight' => 100,
            'is_active' => true,
        ]);

        // Equipment (rarity 4)
        MstGachaPrize::create([
            'deploy_key' => 2026010101,
            'id' => $this->testGachaId.'_prize_equipment_r4',
            'mst_gacha_id' => $this->testGachaId,
            'rarity' => 4,
            'content_type' => 'equipment',
            'content_mst_id' => 'test_equipment_sword',
            'amount' => 1,
            'weight' => 100,
            'is_active' => true,
        ]);
    }

    /**
     * マスターアイテムを作成
     */
    private function createMasterItems(): void
    {
        MstItem::create([
            'id' => 'test_item_gold',
            'deploy_key' => 2026010101,
            'type' => 'material',
            'effect' => 'none',
            'value' => 0,
        ]);

        MstItem::create([
            'id' => 'test_item_diamond',
            'deploy_key' => 2026010101,
            'type' => 'material',
            'effect' => 'none',
            'value' => 0,
        ]);
    }

    /**
     * Test: ガチャ実行で全てのコンテンツタイプが排出可能（統合テスト）
     *
     * 1連ガチャを引いて、item/unit/equipmentのいずれかが排出されることを確認
     */
    public function test_gacha_draw_works_with_all_content_types(): void
    {
        // Arrange
        $requestData = [
            'mst_gacha_id' => $this->testGachaId,
            'draw_count' => 1, // 1連ガチャ
        ];

        // Act
        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$this->testAccessToken,
        ])->postJson('/api/gacha/draw', $requestData);

        // Assert
        $response->assertStatus(200);

        $data = $response->json();
        $this->assertArrayHasKey('prize_list', $data);
        $this->assertCount(1, $data['prize_list']);

        // prizeが有効なcontent_typeを持っていることを確認
        $this->assertArrayHasKey('content_type', $data['prize_list'][0]);
        $this->assertContains($data['prize_list'][0]['content_type'], ['item', 'unit', 'equipment']);

        // データベース確認：何かしらのコンテンツが配布されている
        // 無償ダイヤの行（free_diamond）は景品ではないので数えない
        $itemCount = TrxItem::where('sys_player_id', $this->testPlayerId)->where('mst_item_id', '!=', 'free_diamond')->count();
        $unitCount = TrxUnit::where('sys_player_id', $this->testPlayerId)->count();
        $equipmentCount = TrxEquipment::where('sys_player_id', $this->testPlayerId)->count();

        $totalCount = $itemCount + $unitCount + $equipmentCount;
        $this->assertEquals(1, $totalCount, 'Should have 1 item distributed');

        // ガチャ実行ログ（log_action_gacha_draw）が Log の Repository 経由でプレイヤーのシャードに 1 行書かれている
        $this->assertSame(
            1,
            DB::connection($this->playerLogConnection($this->testPlayerId))
                ->table('log_action_gacha_draw')
                ->where('sys_player_id', $this->testPlayerId)
                ->where('mst_gacha_id', $this->testGachaId)
                ->count()
        );
    }

    /**
     * Test: ダイヤが足りなければ消費する前に業務エラー（299）を返し、何も変えない
     */
    public function test_gacha_draw_without_enough_diamond_returns_business_error(): void
    {
        $this->seedFreeDiamond($this->testPlayerId, 50);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$this->testAccessToken,
        ])->postJson('/api/gacha/draw', [
            'mst_gacha_id' => $this->testGachaId,
            'draw_count' => 1, // 100ダイヤ必要
        ]);

        $response->assertStatus(299);
        $this->assertSame(GameErrorCode::DIAMOND_NOT_ENOUGH, $response->json('error_code'));

        $this->assertSame(50, $this->freeDiamondAmount());
        $this->assertSame(0, TrxItem::where('sys_player_id', $this->testPlayerId)->where('mst_item_id', '!=', 'free_diamond')->count()
            + TrxUnit::where('sys_player_id', $this->testPlayerId)->count()
            + TrxEquipment::where('sys_player_id', $this->testPlayerId)->count());
    }

    /**
     * Test: 無償だけで足りるとき、無償だけを減らし、updated_resources には trx_item_list だけが載る
     */
    public function test_gacha_draw_consumes_free_diamond_only_and_returns_only_trx_item_list(): void
    {
        $this->seedPaidDiamond($this->testPlayerId, 'Apple', 500);

        $response = $this->drawOnce();

        $response->assertStatus(200);
        $this->assertSame(900, $this->freeDiamondAmount());
        $this->assertSame(500, $this->paidAmount('Apple'));
        $this->assertSame(500, $this->balanceTotal('Apple'));
        // 変更のあった方だけ載る。有償は変わっていないので trx_diamond は省略
        $this->assertArrayNotHasKey('trx_diamond', $response->json('updated_resources'));
        $freeDiamond = collect($response->json('updated_resources.trx_item_list'))->firstWhere('mst_item_id', 'free_diamond');
        $this->assertSame(900, $freeDiamond['free_amount']);
    }

    /**
     * Test: 無償を使い切って有償にまたがる。無償の行は 0 で残り、paid_amount と balance が連動して減る
     */
    public function test_gacha_draw_consumes_free_then_paid_and_returns_both(): void
    {
        $this->seedFreeDiamond($this->testPlayerId, 30);
        $this->seedPaidDiamond($this->testPlayerId, 'Apple', 500);

        $response = $this->drawOnce();

        $response->assertStatus(200);
        // 100 = 無償 30 + 有償 70
        $this->assertSame(0, $this->freeDiamondAmount());
        $this->assertSame(1, DB::connection($this->playerConnection($this->testPlayerId))->table('trx_item')
            ->where('sys_player_id', $this->testPlayerId)->where('mst_item_id', 'free_diamond')->count());
        $this->assertSame(430, $this->paidAmount('Apple'));
        $this->assertSame(430, $this->balanceTotal('Apple'));

        // 両方載る。trx_diamond は単数のオブジェクトで、free_amount は無い
        $freeDiamond = collect($response->json('updated_resources.trx_item_list'))->firstWhere('mst_item_id', 'free_diamond');
        $this->assertSame(0, $freeDiamond['free_amount']);
        $this->assertSame('Apple', $response->json('updated_resources.trx_diamond.platform'));
        $this->assertSame(430, $response->json('updated_resources.trx_diamond.paid_amount'));
        $this->assertArrayNotHasKey('free_amount', $response->json('updated_resources.trx_diamond'));
        $this->assertArrayNotHasKey('trx_diamond_list', $response->json('updated_resources'));
    }

    /**
     * Test: コスト paid_diamond は有償だけを減らす（無償は触らない）
     */
    public function test_gacha_draw_with_paid_diamond_cost_consumes_paid_only(): void
    {
        $this->changeSingleDrawCost('paid_diamond', 'paid_diamond');
        $this->seedPaidDiamond($this->testPlayerId, 'Apple', 500);

        $response = $this->drawOnce();

        $response->assertStatus(200);
        $this->assertSame(1000, $this->freeDiamondAmount());
        $this->assertSame(400, $this->paidAmount('Apple'));
        $this->assertSame(400, $this->balanceTotal('Apple'));
        $freeDiamondRows = collect($response->json('updated_resources.trx_item_list') ?? [])->where('mst_item_id', 'free_diamond');
        $this->assertCount(0, $freeDiamondRows);
        $this->assertSame(400, $response->json('updated_resources.trx_diamond.paid_amount'));
    }

    /**
     * Test: 他 platform（Google）の有償は、X-Platform（Apple）のガチャのコストに使えない
     */
    public function test_gacha_draw_does_not_use_paid_diamond_of_other_platform(): void
    {
        $this->seedFreeDiamond($this->testPlayerId, 50);
        $this->seedPaidDiamond($this->testPlayerId, 'Google', 500);

        $response = $this->drawOnce();

        $response->assertStatus(299);
        $this->assertSame(GameErrorCode::DIAMOND_NOT_ENOUGH, $response->json('error_code'));
        $this->assertSame(50, $this->freeDiamondAmount());
        $this->assertSame(500, $this->paidAmount('Google'));
        $this->assertSame(500, $this->balanceTotal('Google'));
    }

    /**
     * Test: balance が paid_amount に満たないデータ不整合は、無償・有償・balance のすべてを巻き戻す
     */
    public function test_gacha_draw_rolls_back_everything_when_balance_is_less_than_paid_amount(): void
    {
        $connection = DB::connection($this->playerConnection($this->testPlayerId));
        $this->seedFreeDiamond($this->testPlayerId, 30);
        $this->seedPaidDiamond($this->testPlayerId, 'Apple', 500);
        // 不整合を作る: balance だけを 30 に減らす（有償 70 を引ききれない）
        $connection->table('trx_diamond_balance')->where('sys_player_id', $this->testPlayerId)->update(['current_amount' => 30]);

        $response = $this->drawOnce();

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertNotSame(GameErrorCode::DIAMOND_NOT_ENOUGH, $response->json('error_code'));
        $this->assertSame(30, $this->freeDiamondAmount());
        $this->assertSame(500, $this->paidAmount('Apple'));
        $this->assertSame(30, $this->balanceTotal('Apple'));
    }

    /**
     * Test: コスト cost_type = item で free_diamond を指すマスターは、所持していても拒否され何も変わらない
     */
    public function test_gacha_draw_rejects_free_diamond_as_item_cost(): void
    {
        $this->changeSingleDrawCost('item', 'free_diamond');

        $response = $this->drawOnce();

        $response->assertStatus(299);
        $this->assertSame(GameErrorCode::INVALID_ITEM_TYPE, $response->json('error_code'));
        $this->assertSame(1000, $this->freeDiamondAmount());
    }

    /**
     * Test: 1 回引くと、応答の日次・累計は DB の値と一致する（二重に足されない）
     */
    public function test_single_draw_response_matches_db_counts(): void
    {
        $response = $this->drawOnce();

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('daily_draw_count'));
        $this->assertSame(1, $response->json('total_draw_count'));
        $this->assertSame($this->trxGachaRow()->daily_draw_count, $response->json('daily_draw_count'));
        $this->assertSame($this->trxGachaRow()->total_draw_count, $response->json('total_draw_count'));
    }

    /**
     * Test: 10 連は日次・累計とも +10。応答は DB と一致する
     */
    public function test_ten_draw_adds_ten_to_daily_and_total_and_matches_response(): void
    {
        $response = $this->drawTimes(10);

        $response->assertStatus(200);
        $this->assertCount(10, $response->json('prize_list'));
        $row = $this->trxGachaRow();
        $this->assertSame(10, $row->daily_draw_count);
        $this->assertSame(10, $row->total_draw_count);
        $this->assertSame(10, $response->json('daily_draw_count'));
        $this->assertSame(10, $response->json('total_draw_count'));
        $this->assertSame(10, $response->json('trx_gacha.daily_draw_count'));
        $this->assertSame(10, $response->json('trx_gacha.total_draw_count'));
    }

    /**
     * Test: 1 回の後の 10 連で、応答は加算後の値（11）で DB と一致する
     */
    public function test_draw_after_draw_accumulates_once(): void
    {
        $this->seedFreeDiamond($this->testPlayerId, 2000);
        $this->drawOnce()->assertStatus(200);

        $response = $this->drawTimes(10);

        $response->assertStatus(200);
        $row = $this->trxGachaRow();
        $this->assertSame(11, $row->daily_draw_count);
        $this->assertSame(11, $row->total_draw_count);
        $this->assertSame(11, $response->json('daily_draw_count'));
        $this->assertSame(11, $response->json('total_draw_count'));
    }

    /**
     * Test: 日次の上限。残り 1 回で 10 連は 19004、何も変わらない
     */
    public function test_ten_draw_with_one_remaining_is_rejected_by_daily_limit(): void
    {
        $this->setDailyLimit(10);
        $this->seedFreeDiamond($this->testPlayerId, 2000);
        $this->drawTimes(1)->assertStatus(200);
        $this->drawTimes(1)->assertStatus(200);
        $this->drawTimes(1)->assertStatus(200);
        $this->drawTimes(1)->assertStatus(200);
        $this->drawTimes(1)->assertStatus(200);
        $this->drawTimes(1)->assertStatus(200);
        $this->drawTimes(1)->assertStatus(200);
        $this->drawTimes(1)->assertStatus(200);
        $this->drawTimes(1)->assertStatus(200);
        // 9 回引いたので残り 1 回
        $diamondBefore = $this->freeDiamondAmount();

        $response = $this->drawTimes(10);

        $response->assertStatus(299);
        $this->assertSame(GameErrorCode::GACHA_DAILY_LIMIT_EXCEEDED, $response->json('error_code'));
        $this->assertSame($diamondBefore, $this->freeDiamondAmount());
        $this->assertSame(9, $this->trxGachaRow()->daily_draw_count);

        // 残り 1 回の 1 回引きは通り、上限ちょうど（10）になる。その次は 19004
        $this->drawTimes(1)->assertStatus(200);
        $this->assertSame(10, $this->trxGachaRow()->daily_draw_count);
        $this->drawTimes(1)->assertStatus(299);
    }

    /**
     * Test: 日次の上限。残り 10 回なら 10 連は通る（ちょうど上限になる）
     */
    public function test_ten_draw_with_ten_remaining_passes_daily_limit(): void
    {
        $this->setDailyLimit(10);

        $response = $this->drawTimes(10);

        $response->assertStatus(200);
        $this->assertSame(10, $this->trxGachaRow()->daily_draw_count);
        $this->assertSame(10, $response->json('daily_draw_count'));

        // 次は上限超過
        $this->drawTimes(1)->assertStatus(299);
    }

    /**
     * Test: 応答の trx_gacha は単数のオブジェクトで、updated_resources には載らない
     */
    public function test_response_has_trx_gacha_object_outside_updated_resources(): void
    {
        $response = $this->drawOnce();

        $response->assertStatus(200);
        $trxGacha = $response->json('trx_gacha');
        $this->assertSame(
            ['current_step', 'daily_draw_count', 'daily_reset_at', 'is_delete', 'mst_gacha_id', 'total_draw_count'],
            collect(array_keys($trxGacha))->sort()->values()->all()
        );
        $this->assertSame($this->testGachaId, $trxGacha['mst_gacha_id']);
        $this->assertSame(1, $trxGacha['current_step']);
        $this->assertFalse($trxGacha['is_delete']);
        $this->assertArrayNotHasKey('total_reset_at', $trxGacha);
        $this->assertArrayNotHasKey('sys_player_id', $trxGacha);

        // daily_reset_at は DB の値（ISO 8601 にそろえたもの）
        $dbValue = $this->trxGachaRow()->daily_reset_at;
        $this->assertSame(ClockUtility::parse($dbValue)->toIso8601String(), $trxGacha['daily_reset_at']);

        $this->assertArrayNotHasKey('trx_gacha', $response->json('updated_resources'));
        $this->assertArrayNotHasKey('trx_gacha_list', $response->json('updated_resources'));
    }

    /**
     * Test: last_login_at が区切りより前なら DAY_CHANGED（1700）。書き込みは起きない
     */
    public function test_draw_returns_day_changed_when_last_login_is_before_day_start(): void
    {
        $this->setLastLoginAt(ClockUtility::calcGameDayStart()->subSecond()->format('Y-m-d H:i:s'));

        $response = $this->drawOnce();

        $response->assertStatus(299);
        $this->assertSame(GameErrorCode::DAY_CHANGED, $response->json('error_code'));
        $this->assertSame(1700, $response->json('error_code'));
        $this->assertSame(1000, $this->freeDiamondAmount());
        $this->assertNull($this->trxGachaRow());
        $this->assertSame(0, DB::connection($this->playerLogConnection($this->testPlayerId))
            ->table('log_action_gacha_draw')->where('sys_player_id', $this->testPlayerId)->count());
    }

    /**
     * Test: last_login_at が区切りちょうど以上なら通る
     */
    public function test_draw_passes_when_last_login_is_at_or_after_day_start(): void
    {
        $this->setLastLoginAt(ClockUtility::calcGameDayStart()->format('Y-m-d H:i:s'));

        $this->drawOnce()->assertStatus(200);
    }

    private function trxGachaRow(): ?object
    {
        return DB::connection($this->playerConnection($this->testPlayerId))->table('trx_gacha')
            ->where('sys_player_id', $this->testPlayerId)->where('mst_gacha_id', $this->testGachaId)->first();
    }

    private function drawTimes(int $drawCount): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->testAccessToken])
            ->postJson('/api/gacha/draw', [
                'mst_gacha_id' => $this->testGachaId,
                'draw_count' => $drawCount,
            ]);
    }

    private function setDailyLimit(int $dailyLimit): void
    {
        DB::connection('master')->table('mst_gacha')->where('id', $this->testGachaId)->update(['daily_limit' => $dailyLimit]);
        $this->refreshMstCache();
    }

    private function setLastLoginAt(string $lastLoginAt): void
    {
        DB::connection('system')->table('sys_player')->where('id', $this->testPlayerId)->update(['last_login_at' => $lastLoginAt]);
    }

    /**
     * 1 連と 10 連の後、応答の日次・累計は、DB に保存された値と一致する（加算は 1 回だけ）
     */
    public function test_draw_response_counts_match_the_stored_progress_for_one_and_ten_draws(): void
    {
        $this->setPlayerDiamond(10000);

        $this->drawOnce()->assertOk();
        $afterOne = $this->storedProgress();
        $this->assertSame(1, $afterOne->daily_draw_count);
        $this->assertSame(1, $afterOne->total_draw_count);

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$this->testAccessToken])
            ->postJson('/api/gacha/draw', ['mst_gacha_id' => $this->testGachaId, 'draw_count' => 10]);
        $response->assertOk();

        $afterTen = $this->storedProgress();
        $this->assertSame(11, $afterTen->daily_draw_count);
        $this->assertSame(11, $afterTen->total_draw_count);
        $this->assertSame($afterTen->daily_draw_count, $response->json('daily_draw_count'));
        $this->assertSame($afterTen->total_draw_count, $response->json('total_draw_count'));
    }

    /**
     * 日次の上限は引いた回数で数える。上限 10 のとき、10 連の後の 1 連は拒否される
     */
    public function test_daily_limit_counts_drawn_times_so_a_single_draw_after_a_ten_draw_is_refused(): void
    {
        $this->setPlayerDiamond(10000);
        DB::connection('master')->table('mst_gacha')->where('id', $this->testGachaId)->update(['daily_limit' => 10]);
        $this->refreshMstCache();

        $this->withHeaders(['Authorization' => 'Bearer '.$this->testAccessToken])
            ->postJson('/api/gacha/draw', ['mst_gacha_id' => $this->testGachaId, 'draw_count' => 10])
            ->assertOk();

        $response = $this->drawOnce();

        $this->assertSame(GameErrorCode::GACHA_DAILY_LIMIT_EXCEEDED, $response->json('error_code'));
    }

    /**
     * Test: 選択式のボーナスで候補 ID が無いと 19008。コスト・進行・履歴は残らない（ロールバック）
     */
    public function test_choice_draw_without_candidate_returns_19008_and_rolls_back(): void
    {
        $this->createChoiceGachaMasterData();
        $this->seedFreeDiamond($this->testPlayerId, 1000);

        $response = $this->postDraw(self::CHOICE_GACHA_ID, 1);

        $response->assertStatus(299);
        $this->assertSame(GameErrorCode::GACHA_CANDIDATE_REQUIRED, $response->json('error_code'));
        $this->assertChoiceDrawRolledBack();
    }

    /**
     * Test: 選択式のボーナスで候補 ID が存在しない・ボーナスと不一致なら 19007。ロールバックされる
     */
    public function test_choice_draw_with_invalid_candidate_returns_19007_and_rolls_back(): void
    {
        $this->createChoiceGachaMasterData();
        $this->seedFreeDiamond($this->testPlayerId, 1000);

        $response = $this->postDraw(self::CHOICE_GACHA_ID, 1, 'no_such_candidate');

        $response->assertStatus(299);
        $this->assertSame(GameErrorCode::GACHA_CANDIDATE_NOT_FOUND, $response->json('error_code'));
        $this->assertChoiceDrawRolledBack();
    }

    /**
     * Test: 有効な候補 ID なら 200。候補の景品が付与され、コストと進行が 1 回分だけ反映される
     */
    public function test_choice_draw_with_valid_candidate_succeeds(): void
    {
        $this->createChoiceGachaMasterData();
        $this->seedFreeDiamond($this->testPlayerId, 1000);

        $response = $this->postDraw(self::CHOICE_GACHA_ID, 1, self::CHOICE_CANDIDATE_ID);

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('prize_list'));
        $this->assertSame(900, $this->freeDiamondAmount());
        $this->assertSame(1, (int) $this->choiceTrxGachaRow()->daily_draw_count);
    }

    private const CHOICE_GACHA_ID = 'test_gacha_choice';

    private const CHOICE_CANDIDATE_ID = 'test_choice_candidate_gold';

    /**
     * 選択式（choice）のボーナスを 1 回目に持つガチャを作る
     */
    private function createChoiceGachaMasterData(): void
    {
        MstGacha::create([
            'id' => self::CHOICE_GACHA_ID,
            'deploy_key' => 2026010101,
            'sort_desc' => 100,
            'is_active' => true,
            'start_at' => ClockUtility::now()->subDay(),
            'end_at' => ClockUtility::now()->addDay(),
            'daily_limit' => 0,
            'has_step_up' => true,
        ]);

        MstGachaCost::create([
            'id' => self::CHOICE_GACHA_ID.'_cost_1',
            'deploy_key' => 2026010101,
            'mst_gacha_id' => self::CHOICE_GACHA_ID,
            'draw_count' => 1,
            'cost_type' => 'diamond',
            'cost_mst_id' => 'diamond',
            'cost_amount' => 100,
        ]);

        MstGachaStep::create([
            'deploy_key' => 2026010101,
            'id' => self::CHOICE_GACHA_ID.'_step_1',
            'mst_gacha_id' => self::CHOICE_GACHA_ID,
            'step_number' => 1,
            'draw_count' => 1,
            'is_loop_start' => true,
            'is_active' => true,
        ]);

        MstGachaStepBonus::create([
            'deploy_key' => 2026010101,
            'id' => self::CHOICE_GACHA_ID.'_bonus_1',
            'mst_gacha_step_id' => self::CHOICE_GACHA_ID.'_step_1',
            'position' => 1,
            'bonus_count' => 1,
            'selection_type' => 'choice',
            'bonus_rarity' => 3,
            'bonus_content_type' => null,
            'is_pickup_only' => false,
            'is_active' => true,
        ]);

        MstGachaStepBonusContent::create([
            'deploy_key' => 2026010101,
            'id' => self::CHOICE_CANDIDATE_ID,
            'mst_gacha_step_bonus_id' => self::CHOICE_GACHA_ID.'_bonus_1',
            'content_type' => 'item',
            'content_mst_id' => 'test_item_gold',
            'content_quantity' => 1,
            'amount' => 1,
            'weight' => 1,
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $this->refreshMstCache();
    }

    private function postDraw(string $gachaId, int $drawCount, ?string $candidateId = null): TestResponse
    {
        $body = ['mst_gacha_id' => $gachaId, 'draw_count' => $drawCount];
        if ($candidateId !== null) {
            $body['selected_candidate_id'] = $candidateId;
        }

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->testAccessToken])
            ->postJson('/api/gacha/draw', $body);
    }

    private function choiceTrxGachaRow(): ?object
    {
        return DB::connection($this->playerConnection($this->testPlayerId))->table('trx_gacha')
            ->where('sys_player_id', $this->testPlayerId)->where('mst_gacha_id', self::CHOICE_GACHA_ID)->first();
    }

    /**
     * 失敗した選択式の引きで、コストは残り、進行と履歴は作られない
     */
    private function assertChoiceDrawRolledBack(): void
    {
        $this->assertSame(1000, $this->freeDiamondAmount());
        $this->assertNull($this->choiceTrxGachaRow());
        $this->assertSame(0, DB::connection($this->playerLogConnection($this->testPlayerId))
            ->table('log_action_gacha_draw')->where('sys_player_id', $this->testPlayerId)->count());
    }

    /**
     * Test: login で日次をリセットした直後の draw は、区切りを書き直さず、回数は 0 から数える（設計 C10(5)）
     */
    public function test_draw_after_login_reset_keeps_the_boundary_and_counts_from_zero(): void
    {
        $start = ClockUtility::calcGameDayStart();
        // 前の日の行（区切りより前）。login で日次の回数は 0 に戻る
        DB::connection($this->playerConnection($this->testPlayerId))->table('trx_gacha')->insert([
            'sys_player_id' => $this->testPlayerId,
            'mst_gacha_id' => $this->testGachaId,
            'current_step' => 1,
            'daily_draw_count' => 5,
            'daily_reset_at' => $start->copy()->subSecond()->format('Y-m-d H:i:s'),
            'total_draw_count' => 5,
            'total_reset_at' => $start->copy()->subSecond()->format('Y-m-d H:i:s'),
            'is_delete' => false,
        ]);
        $this->seedFreeDiamond($this->testPlayerId, 1000);

        ApiSession::clearForTest();
        app(QueryManagerInterface::class)->clear();
        $this->withHeaders(['Authorization' => 'Bearer '.$this->testAccessToken])->postJson('/api/auth/login')->assertOk();
        $this->assertSame($start->format('Y-m-d H:i:s'), (string) $this->storedProgress()->daily_reset_at);
        $this->assertSame(0, (int) $this->storedProgress()->daily_draw_count);

        ApiSession::clearForTest();
        app(QueryManagerInterface::class)->clear();
        $response = $this->drawTimes(1);

        $response->assertStatus(200);
        $row = $this->storedProgress();
        $this->assertSame(1, (int) $row->daily_draw_count);
        $this->assertSame(6, (int) $row->total_draw_count);
        // draw の checkAndResetDaily は区切りを書き直さない（now にしない）
        $this->assertSame($start->format('Y-m-d H:i:s'), (string) $row->daily_reset_at);
    }

    /**
     * Test: 1700 は冪等に保存される。同じキーの再送は HIT で 1700 を返し、コスト・履歴は書かれない
     */
    public function test_day_changed_error_is_replayed_from_idempotency_cache(): void
    {
        $this->setLastLoginAt(ClockUtility::calcGameDayStart()->subSecond()->format('Y-m-d H:i:s'));
        $this->seedFreeDiamond($this->testPlayerId, 1000);

        $first = $this->postDrawWithKey('req-gacha-day-changed-1');
        $first->assertStatus(299);
        $this->assertSame(GameErrorCode::DAY_CHANGED, $first->json('error_code'));
        $this->assertSame(0, DB::connection($this->playerLogConnection($this->testPlayerId))
            ->table('log_action_gacha_draw')->where('sys_player_id', $this->testPlayerId)->count());

        // 同じキーの再送は、キャッシュから同じ 1700 が返る（コスト・履歴は書かれない）
        $replay = $this->postDrawWithKey('req-gacha-day-changed-1');
        $replay->assertStatus(299);
        $this->assertSame(GameErrorCode::DAY_CHANGED, $replay->json('error_code'));
        $this->assertSame('HIT', $replay->headers->get('X-Idempotency-Cache'));
        $this->assertSame(1000, $this->freeDiamondAmount());
        $this->assertNull($this->trxGachaRow());
        $this->assertSame(0, DB::connection($this->playerLogConnection($this->testPlayerId))
            ->table('log_action_gacha_draw')->where('sys_player_id', $this->testPlayerId)->count());
    }

    private function postDrawWithKey(string $uniqueRequestId): TestResponse
    {
        ApiSession::clearForTest();
        app(QueryManagerInterface::class)->clear();

        return $this->withHeaders([
            'Authorization' => 'Bearer '.$this->testAccessToken,
            'X-Unique-Request-Identifier' => $uniqueRequestId,
        ])->postJson('/api/gacha/draw', ['mst_gacha_id' => $this->testGachaId, 'draw_count' => 1]);
    }

    private function setPlayerDiamond(int $amount): void
    {
        DB::connection($this->playerConnection($this->testPlayerId))->table('trx_diamond_balance')
            ->where('sys_player_id', $this->testPlayerId)->update(['current_amount' => $amount]);
    }

    private function storedProgress(): object
    {
        return DB::connection($this->playerConnection($this->testPlayerId))->table('trx_gacha')
            ->where('sys_player_id', $this->testPlayerId)->where('mst_gacha_id', $this->testGachaId)->firstOrFail();
    }

    private function drawOnce(): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->testAccessToken])
            ->postJson('/api/gacha/draw', [
                'mst_gacha_id' => $this->testGachaId,
                'draw_count' => 1, // コスト 100
            ]);
    }

    /**
     * 単発のコスト（100）の種類を差し替える
     */
    private function changeSingleDrawCost(string $costType, string $costMstId): void
    {
        DB::connection('master')->table('mst_gacha_cost')
            ->where('id', $this->testGachaId.'_cost_1')
            ->update(['cost_type' => $costType, 'cost_mst_id' => $costMstId]);
        $this->refreshMstCache();
    }

    private function freeDiamondAmount(): int
    {
        return (int) DB::connection($this->playerConnection($this->testPlayerId))->table('trx_item')
            ->where('sys_player_id', $this->testPlayerId)->where('mst_item_id', 'free_diamond')->value('free_amount');
    }

    private function paidAmount(string $platform): int
    {
        return (int) DB::connection($this->playerConnection($this->testPlayerId))->table('trx_diamond')
            ->where('sys_player_id', $this->testPlayerId)->where('platform', $platform)->value('paid_amount');
    }

    /**
     * その platform の trx_diamond_balance の current_amount の合計
     */
    private function balanceTotal(string $platform): int
    {
        return (int) DB::connection($this->playerConnection($this->testPlayerId))->table('trx_diamond_balance')
            ->where('sys_player_id', $this->testPlayerId)->where('platform', $platform)->sum('current_amount');
    }
}
