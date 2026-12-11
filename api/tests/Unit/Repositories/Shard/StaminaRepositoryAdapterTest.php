<?php

namespace Tests\Unit\Repositories\Shard;

use App\Persistence\ApiSession;
use App\Repositories\Shard\StaminaRepositoryAdapter;
use App\Repositories\Shard\TrxStaminaRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use NexusStamina\Constants\StaminaConst;
use NexusStamina\DataTransferObjects\Stamina;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * StaminaRepositoryAdapter のテスト
 *
 * Model -> DTO の詰め替えと、DTO の変更が Model に戻ってキューに積まれることを確かめる。
 * 行は RefreshMultipleDatabases のトランザクションで巻き戻る。
 */
class StaminaRepositoryAdapterTest extends TestCase
{
    use RefreshMultipleDatabases;

    private int $playerId;

    private int $otherPlayerId;

    private TrxStaminaRepository $trxRepository;

    private StaminaRepositoryAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->playerId = $this->nonExistentId('sys_player') + 700;
        $this->otherPlayerId = $this->playerId + 1;
        $this->useSessionPlayer($this->playerId, 1);
        $this->assignShard($this->otherPlayerId, 1);

        $this->trxRepository = new TrxStaminaRepository(app(ApiSession::class));
        $this->adapter = new StaminaRepositoryAdapter($this->trxRepository);
    }

    protected function tearDown(): void
    {
        Cache::forget("shard:player:{$this->playerId}");
        Cache::forget("shard:player:{$this->otherPlayerId}");
        ApiSession::clearForTest();

        parent::tearDown();
    }

    private function insertRow(int $sysPlayerId, string $type, int $current, float $multiplier = 1.0): void
    {
        DB::connection('shard1')->table('trx_stamina')->insert([
            'sys_player_id' => $sysPlayerId,
            'type' => $type,
            'current_stamina' => $current,
            'recovery_rate_multiplier' => $multiplier,
            'last_recovery_at' => '2026-03-15 12:00:00',
        ]);
    }

    #[Test]
    public function 指定したプレイヤーとタイプのスタミナをdtoで返す(): void
    {
        $this->insertRow($this->playerId, StaminaConst::TYPE_NORMAL, 40, 1.5);

        $dto = $this->adapter->selectByPlayerAndType($this->playerId, StaminaConst::TYPE_NORMAL);

        $this->assertInstanceOf(Stamina::class, $dto);
        $this->assertSame($this->playerId, $dto->getSysPlayerId());
        $this->assertSame(40, $dto->getCurrentStamina());
        $this->assertSame(1.5, $dto->getRecoveryRateMultiplier());
    }

    #[Test]
    public function 行が無ければnullを返す(): void
    {
        $this->assertNull($this->adapter->selectByPlayerAndType($this->playerId, StaminaConst::TYPE_PVP));
    }

    #[Test]
    public function 全タイプの取得は自分の行だけをdtoの配列にする(): void
    {
        $this->insertRow($this->playerId, StaminaConst::TYPE_NORMAL, 40);
        $this->insertRow($this->playerId, StaminaConst::TYPE_RAID, 3);

        $list = $this->adapter->selectAllByPlayer($this->playerId);

        $this->assertCount(2, $list);
        $this->assertEqualsCanonicalizing(
            [StaminaConst::TYPE_NORMAL, StaminaConst::TYPE_RAID],
            array_map(fn (Stamina $s) => $s->getType(), $list)
        );
    }

    #[Test]
    public function 全タイプの取得はセッション以外のプレイヤー_i_dには空を返す(): void
    {
        $this->insertRow($this->playerId, StaminaConst::TYPE_NORMAL, 40);

        // 取得元はセッションのプレイヤー。引数が別人なら混ぜない
        $this->assertSame([], $this->adapter->selectAllByPlayer($this->otherPlayerId));
    }

    #[Test]
    public function persistはdtoの変更を行に反映してキューに積む(): void
    {
        $this->insertRow($this->playerId, StaminaConst::TYPE_NORMAL, 40);
        $dto = $this->adapter->selectByPlayerAndType($this->playerId, StaminaConst::TYPE_NORMAL);
        $dto->setCurrentStamina(12);
        $dto->setRecoveryRateMultiplier(2.0);
        $dto->setLastRecoveryAt('2026-03-16 01:02:03');

        $this->adapter->persist($dto);
        $this->flushQueue();

        $this->assertDatabaseHas('trx_stamina', [
            'sys_player_id' => $this->playerId,
            'type' => StaminaConst::TYPE_NORMAL,
            'current_stamina' => 12,
            'recovery_rate_multiplier' => '2.00',
            'last_recovery_at' => '2026-03-16 01:02:03',
        ], 'shard1');
    }

    #[Test]
    public function persistは行が無いdtoを何も積まずに無視する(): void
    {
        $dto = new Stamina($this->playerId, StaminaConst::TYPE_EVENT, 5, 1.0, '2026-03-15 12:00:00');

        $this->adapter->persist($dto);

        $this->assertSame([], $this->trxRepository->getQueuedModels());
    }

    #[Test]
    public function insertは新規行としてキューに積み同じdtoを返す(): void
    {
        $dto = new Stamina($this->playerId, StaminaConst::TYPE_EVENT, 25, 1.5, '2026-03-15 12:00:00');

        $returned = $this->adapter->insert($dto);
        $this->flushQueue();

        $this->assertSame($dto, $returned);
        $this->assertDatabaseHas('trx_stamina', [
            'sys_player_id' => $this->playerId,
            'type' => StaminaConst::TYPE_EVENT,
            'current_stamina' => 25,
            'recovery_rate_multiplier' => '1.50',
        ], 'shard1');
    }
}
