<?php

namespace Tests\Feature\Domain\InAppPurchase\UseCases;

use App\Domain\InAppPurchase\Services\InAppPurchasePackService;
use App\Domain\InAppPurchase\UseCases\BuyPackUseCase;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Models\Master\MstInAppPurchase;
use App\Models\Master\MstInAppPurchaseContent;
use App\Persistence\ApiSession;
use Illuminate\Support\Facades\DB;
use Nexus\Core\UnitOfWork\Persistence\QueryManager;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * パック購入のテスト
 *
 * トランザクションを _BaseBuyUseCase に集約したため、
 * 購入・VIP付与・課金ログが1つのトランザクションで完了することを確認する。
 */
class BuyPackUseCaseTest extends TestCase
{
    use PreparesPurchaseFixtures;
    use RefreshMultipleDatabases;

    private const DEPLOY_KEY = 2026010101;

    private const PRICE_MICROS = 980_000_000;

    private const VIP_POINT = 98;

    private int $sysPlayerId = 1;

    private QueryManager $queryManager;

    public function beginDatabaseTransaction(): void
    {
        // QueryManagerで明示的に制御するため自動ラップしない
    }

    protected function setUp(): void
    {
        parent::setUp();

        ApiSession::clearForTest();
        $this->useSessionPlayer($this->sysPlayerId);
        // UseCase は body の platform と X-Platform（ApiSession）の一致を最初に確かめる。
        // 既定は Google。Apple で買うテストは呼ぶ前に setPlatform('Apple') する
        ApiSession::setPlatform('Google');
        $this->queryManager = app(QueryManager::class);

        config([
            'services.google_play.package_name' => 'com.example.nexus',
            'services.google_play.service_account' => json_encode([
                'client_email' => 'nexus@example.iam.gserviceaccount.com', // private-info:allow（ダミーのサービスアカウント）
                'private_key' => $this->generatePrivateKey(),
            ]),
        ]);

        cache()->flush();
        $this->cleanUp();
        $this->createPlayer();
        $this->fakeGooglePlay();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        ApiSession::clearForTest();
        $this->queryManager->clear();
        parent::tearDown();
    }

    #[Test]
    public function パック購入で無償ダイヤとアイテムが付与される(): void
    {
        $mstInAppPurchase = $this->createProduct('pack');
        $this->createPackContents($mstInAppPurchase->getId());

        $result = app(BuyPackUseCase::class)->handle(
            $this->sysPlayerId,
            $mstInAppPurchase,
            'Google',
            'google_play',
            'purchase-token-pack',
            'GPA.PACK-0001',
            'pack_starter'
        );

        $this->queryManager->execAllQuery();

        // 無償ダイヤは trx_item の free_diamond に入る（trx_diamond には free_amount の列が無い）
        $freeDiamond = DB::connection('shard1')->table('trx_item')
            ->where('sys_player_id', $this->sysPlayerId)->where('mst_item_id', 'free_diamond')->first();
        $this->assertSame(300, $freeDiamond->free_amount);
        $this->assertSame(0, $freeDiamond->paid_amount);

        // パックは有償ダイヤを含まないので trx_diamond・trx_diamond_balance の行は作らない
        $this->assertSame(0, DB::connection('shard1')->table('trx_diamond')
            ->where('sys_player_id', $this->sysPlayerId)->count());
        $this->assertSame(0, DB::connection('shard1')->table('trx_diamond_balance')
            ->where('sys_player_id', $this->sysPlayerId)->count());

        $item = DB::connection('shard1')->table('trx_item')
            ->where('sys_player_id', $this->sysPlayerId)->where('mst_item_id', 'item_potion_001')->first();
        $this->assertSame(5, $item->free_amount);

        // rewards の無償ダイヤは他のアイテムと同じ形（type: item, mst_item_id: free_diamond）。
        // 応答は rewards と updated_resources だけで、paid_diamond_amount は載せない
        $array = $result->toArray();
        $this->assertEqualsCanonicalizing(['rewards', 'updated_resources'], array_keys($array));
        $this->assertContains(
            ['type' => 'item', 'mst_item_id' => 'free_diamond', 'amount' => 300],
            $array['rewards'],
        );

        $this->assertVipPointAndLogsRecorded();
    }

    #[Test]
    public function ユニット入りのパックを購入できる(): void
    {
        // grade を入れずに new TrxUnit() を組むと NOT NULL で落ち、
        // 採番前の id を返そうとすると TypeError になる。
        // ユニットの組み立てはRepositoryに任せる
        $mstInAppPurchase = $this->createProduct('pack');
        $this->createUnitContent($mstInAppPurchase->getId(), amount: 2);

        $result = app(BuyPackUseCase::class)->handle(
            $this->sysPlayerId,
            $mstInAppPurchase,
            'Google',
            'google_play',
            'purchase-token-pack',
            'GPA.PACK-0002',
            'pack_unit'
        );

        $this->queryManager->execAllQuery();

        $units = DB::connection('shard1')->table('trx_unit')
            ->where('sys_player_id', $this->sysPlayerId)->get();

        $this->assertCount(2, $units, '個数ぶんのユニットが作られる');
        $this->assertSame('unit_001', $units[0]->mst_unit_id);
        $this->assertSame(1, $units[0]->grade, 'グレードの初期値が入る');
        $this->assertSame(1, $units[0]->level);
        $this->assertSame(0, (int) $units[0]->level_exp);

        $rewards = $result->toArray()['rewards'];
        $this->assertSame('unit', $rewards[0]['type']);
        $this->assertSame('unit_001', $rewards[0]['mst_unit_id']);
        $this->assertSame(2, $rewards[0]['amount']);
    }

    #[Test]
    public function 装備入りのパックを購入できる(): void
    {
        $mstInAppPurchase = $this->createProduct('pack');
        $this->createEquipmentContent($mstInAppPurchase->getId(), amount: 2);

        $result = app(BuyPackUseCase::class)->handle(
            $this->sysPlayerId,
            $mstInAppPurchase,
            'Google',
            'google_play',
            'purchase-token-pack-equipment',
            'GPA.PACK-0003',
            'pack_equipment'
        );

        $this->queryManager->execAllQuery();

        $equipments = DB::connection('shard1')->table('trx_equipment')
            ->where('sys_player_id', $this->sysPlayerId)->get();

        $this->assertCount(2, $equipments, '個数ぶんの装備が作られる');
        $this->assertSame('equipment_001', $equipments[0]->mst_equipment_id);
        $this->assertSame(1, $equipments[0]->grade, 'グレードの初期値が入る');
        $this->assertSame(1, $equipments[0]->level);

        $rewards = $result->toArray()['rewards'];
        $this->assertSame('equipment', $rewards[0]['type']);
        $this->assertSame('equipment_001', $rewards[0]['mst_equipment_id']);
        $this->assertSame(2, $rewards[0]['amount']);
    }

    #[Test]
    public function 装備の初期グレードとレベルはコンテンツのオプションに従う(): void
    {
        $mstInAppPurchase = $this->createProduct('pack');
        $this->createEquipmentContent($mstInAppPurchase->getId(), amount: 1, option: ['grade' => 2, 'level' => 5]);

        app(BuyPackUseCase::class)->handle(
            $this->sysPlayerId,
            $mstInAppPurchase,
            'Google',
            'google_play',
            'purchase-token-pack-equip-option',
            'GPA.PACK-0005',
            'pack_equip_option'
        );

        $this->queryManager->execAllQuery();

        $equipment = DB::connection('shard1')->table('trx_equipment')
            ->where('sys_player_id', $this->sysPlayerId)->first();
        $this->assertSame(2, $equipment->grade, 'オプションのグレードが入る');
        $this->assertSame(5, $equipment->level, 'オプションのレベルが入る');
    }

    #[Test]
    public function ユニットの初期グレードとレベルはコンテンツのオプションに従う(): void
    {
        $mstInAppPurchase = $this->createProduct('pack');
        $this->createUnitContent($mstInAppPurchase->getId(), amount: 1, option: ['grade' => 3, 'level' => 7]);

        app(BuyPackUseCase::class)->handle(
            $this->sysPlayerId,
            $mstInAppPurchase,
            'Google',
            'google_play',
            'purchase-token-pack-unit-option',
            'GPA.PACK-0006',
            'pack_unit_option'
        );

        $this->queryManager->execAllQuery();

        $unit = DB::connection('shard1')->table('trx_unit')
            ->where('sys_player_id', $this->sysPlayerId)->first();
        $this->assertSame(3, $unit->grade, 'オプションのグレードが入る');
        $this->assertSame(7, $unit->level, 'オプションのレベルが入る');
    }

    #[Test]
    public function 未知のコンテンツ種別は何も付与せずに止める(): void
    {
        // DB の ENUM が未知の種類を弾くので、ここではマスターの関係に未保存の行を差し込んで確かめる
        $mstInAppPurchase = $this->createProduct('pack');
        // 有効な item を未知の種類より前に置く。種類を 1 件ずつ判定する実装へ戻ると、この item が付与されてしまう
        $valid = new MstInAppPurchaseContent([
            'mst_in_app_purchase_id' => $mstInAppPurchase->getId(),
            'content_type' => 'item',
            'content_mst_id' => 'item_potion_001',
            'content_quantity' => 1,
            'amount' => 3,
        ]);
        $content = new MstInAppPurchaseContent([
            'mst_in_app_purchase_id' => $mstInAppPurchase->getId(),
            'content_type' => 'free_diamond',
            'content_mst_id' => 'diamond',
            'content_quantity' => 1,
            'amount' => 1,
        ]);
        $mstInAppPurchase->setRelation('contents', collect([$valid, $content]));

        $this->expectException(GameException::class);
        // 種類だけでなく、API が返すエラーコードも契約として確かめる
        $this->expectExceptionCode(GameErrorCode::INVALID_RESOURCE_TYPE);

        try {
            app(InAppPurchasePackService::class)->purchasePack(
                $this->sysPlayerId,
                $mstInAppPurchase,
                'Google',
                'google_play',
                'purchase-token-unknown-type',
            );
        } finally {
            $this->queryManager->execAllQuery();
            $count = DB::connection('shard1')->table('trx_item')
                ->where('sys_player_id', $this->sysPlayerId)->count();
            $this->assertSame(0, $count, '未知の種類があると何も付与されない');
        }
    }

    #[Test]
    public function 配布数は数量と個数の積になる(): void
    {
        // 報酬の数は amount だけでなく content_quantity × amount（配布総量）で決まる
        $mstInAppPurchase = $this->createProduct('pack');
        $this->createEquipmentContent($mstInAppPurchase->getId(), amount: 2, quantity: 2);

        $result = app(BuyPackUseCase::class)->handle(
            $this->sysPlayerId,
            $mstInAppPurchase,
            'Google',
            'google_play',
            'purchase-token-pack-quantity',
            'GPA.PACK-0004',
            'pack_quantity'
        );

        $this->queryManager->execAllQuery();

        $count = DB::connection('shard1')->table('trx_equipment')
            ->where('sys_player_id', $this->sysPlayerId)->count();
        $this->assertSame(4, $count, '配布総量（2 × 2）ぶんの装備が作られる');

        $rewards = $result->toArray()['rewards'];
        $this->assertSame(4, $rewards[0]['amount'], '応答の amount も配布総量');
    }

    #[Test]
    public function 三種類のコンテンツをまとめて付与できる(): void
    {
        $mstInAppPurchase = $this->createProduct('pack');
        $this->createPackContents($mstInAppPurchase->getId());
        $this->createUnitContent($mstInAppPurchase->getId());

        $result = app(BuyPackUseCase::class)->handle(
            $this->sysPlayerId,
            $mstInAppPurchase,
            'Google',
            'google_play',
            'purchase-token-pack',
            'GPA.PACK-0003',
            'pack_all'
        );

        $this->queryManager->execAllQuery();

        $this->assertCount(3, $result->toArray()['rewards']);

        $this->assertSame(300, DB::connection('shard1')->table('trx_item')
            ->where('sys_player_id', $this->sysPlayerId)->where('mst_item_id', 'free_diamond')->value('free_amount'));
        $this->assertSame(5, DB::connection('shard1')->table('trx_item')
            ->where('sys_player_id', $this->sysPlayerId)->where('mst_item_id', 'item_potion_001')->value('free_amount'));
        $this->assertSame(1, DB::connection('shard1')->table('trx_unit')
            ->where('sys_player_id', $this->sysPlayerId)->count());
    }

    #[Test]
    public function 中身が空のパックでも購入履歴は残る(): void
    {
        $mstInAppPurchase = $this->createProduct('pack');

        $result = app(BuyPackUseCase::class)->handle(
            $this->sysPlayerId,
            $mstInAppPurchase,
            'Google',
            'google_play',
            'purchase-token-pack',
            'GPA.PACK-0004',
            'pack_empty'
        );

        $this->queryManager->execAllQuery();

        // 付与が無いときは rewards キーごと出さない
        $this->assertArrayNotHasKey('rewards', $result->toArray());

        $this->assertDatabaseHas('trx_in_app_purchase', [
            'sys_player_id' => $this->sysPlayerId,
            'mst_in_app_purchase_id' => $mstInAppPurchase->getId(),
        ], 'shard1');
    }

    #[Test]
    public function 購入回数は積み上がる(): void
    {
        $mstInAppPurchase = $this->createProduct('pack');
        $this->createPackContents($mstInAppPurchase->getId());

        foreach (['GPA.PACK-1001', 'GPA.PACK-1002'] as $orderId) {
            app(BuyPackUseCase::class)->handle(
                $this->sysPlayerId,
                $mstInAppPurchase,
                'Google',
                'google_play',
                'purchase-token-'.$orderId,
                $orderId,
                'pack_starter'
            );
            $this->queryManager->execAllQuery();
            $this->queryManager->clear();
        }

        $history = DB::connection('shard1')->table('trx_in_app_purchase')
            ->where('sys_player_id', $this->sysPlayerId)->first();

        $this->assertSame(2, $history->purchase_count);
        $this->assertSame(600, DB::connection('shard1')->table('trx_item')
            ->where('sys_player_id', $this->sysPlayerId)->where('mst_item_id', 'free_diamond')->value('free_amount'));
    }

    #[Test]
    public function 購入回数の上限に達すると次から買えない(): void
    {
        $mstInAppPurchase = $this->createProduct('pack', purchaseLimitCount: 1);
        $this->createPackContents($mstInAppPurchase->getId());

        $this->buy($mstInAppPurchase, 'GPA.PACK-2001');

        try {
            $this->buy($mstInAppPurchase, 'GPA.PACK-2002');
            $this->fail('上限に達しているのに2回目が通ってしまった');
        } catch (GameException $e) {
            $this->assertSame(GameErrorCode::PURCHASE_LIMIT_EXCEEDED, $e->getErrorCode());
        }

        // 2回目は何も付与されない
        $this->assertSame(300, DB::connection('shard1')->table('trx_item')
            ->where('sys_player_id', $this->sysPlayerId)->where('mst_item_id', 'free_diamond')->value('free_amount'));
        $this->assertSame(1, DB::connection('shard1')->table('trx_in_app_purchase')
            ->where('sys_player_id', $this->sysPlayerId)->value('purchase_count'));
    }

    #[Test]
    public function 日次の上限は日付が変われば買い直せる(): void
    {
        $mstInAppPurchase = $this->createProduct('pack', purchaseLimitCount: 1, purchaseLimitReset: 'daily');
        $this->createPackContents($mstInAppPurchase->getId());

        ClockUtility::setNow('2026-03-15 12:00:00');
        $this->buy($mstInAppPurchase, 'GPA.PACK-2101');

        ClockUtility::setNow('2026-03-16 12:00:00');
        $this->buy($mstInAppPurchase, 'GPA.PACK-2102');

        $this->assertSame(600, DB::connection('shard1')->table('trx_item')
            ->where('sys_player_id', $this->sysPlayerId)->where('mst_item_id', 'free_diamond')->value('free_amount'));

        ClockUtility::reset();
    }

    /**
     * 1回ぶん購入してフラッシュする
     */
    private function buy(MstInAppPurchase $mstInAppPurchase, string $orderId): void
    {
        app(BuyPackUseCase::class)->handle(
            $this->sysPlayerId,
            $mstInAppPurchase,
            'Google',
            'google_play',
            'purchase-token-'.$orderId,
            $orderId,
            'pack_limited'
        );

        $this->queryManager->execAllQuery();
        $this->queryManager->clear();
    }

    /**
     * パックに装備のコンテンツを足す
     */
    private function createEquipmentContent(string $mstInAppPurchaseId, int $amount = 1, int $quantity = 1, ?array $option = null): void
    {
        DB::connection('master')->table('mst_in_app_purchase_content')->insert([
            'deploy_key' => self::DEPLOY_KEY,
            'id' => MstInAppPurchaseContent::makeId($mstInAppPurchaseId, 'equipment', 'equipment_001'),
            'mst_in_app_purchase_id' => $mstInAppPurchaseId,
            'content_type' => 'equipment',
            'content_mst_id' => 'equipment_001',
            'content_quantity' => $quantity,
            'content_option' => $option === null ? null : json_encode($option),
            'amount' => $amount,
            'sort_desc' => 4,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * パックにユニットのコンテンツを足す
     */
    private function createUnitContent(string $mstInAppPurchaseId, int $amount = 1, ?array $option = null): void
    {
        DB::connection('master')->table('mst_in_app_purchase_content')->insert([
            'deploy_key' => self::DEPLOY_KEY,
            'id' => MstInAppPurchaseContent::makeId($mstInAppPurchaseId, 'unit', 'unit_001'),
            'mst_in_app_purchase_id' => $mstInAppPurchaseId,
            'content_type' => 'unit',
            'content_mst_id' => 'unit_001',
            'content_quantity' => 1,
            'content_option' => $option === null ? null : json_encode($option),
            'amount' => $amount,
            'sort_desc' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
