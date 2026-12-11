<?php

namespace Tests\Unit\Repositories\System;

use App\Models\System\SysPlayer;
use App\Persistence\ApiSession;
use App\Repositories\System\PlayerRepositoryAdapter;
use App\Repositories\System\SysPlayerRepository;
use Illuminate\Support\Facades\Cache;
use Nexus\Core\DataTransferObjects\Player;
use NexusVip\DataTransferObjects\PlayerVip;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * PlayerRepositoryAdapter のテスト
 *
 * SysPlayer -> DTO の詰め替えと、DTO の変更が Model に戻ることを確かめる。
 * 行は RefreshMultipleDatabases のトランザクションで巻き戻る。
 */
class PlayerRepositoryAdapterTest extends TestCase
{
    use RefreshMultipleDatabases;

    private SysPlayerRepository $sysPlayerRepository;

    private PlayerRepositoryAdapter $adapter;

    private SysPlayer $player;

    protected function setUp(): void
    {
        parent::setUp();

        $this->player = SysPlayer::create([
            'uuid' => 'adapter-uuid-1',
            'my_id' => 'ADPT0001',
            'name' => 'Adapter One',
            'level' => 3,
            'level_exp' => 120,
            'vip_point' => 4_000_100,
            'total_paid_amount' => 1500,
        ]);
        $this->useSessionPlayer($this->player->getId());

        $this->sysPlayerRepository = new SysPlayerRepository;
        $this->adapter = new PlayerRepositoryAdapter($this->sysPlayerRepository);
    }

    protected function tearDown(): void
    {
        Cache::forget('shard:player:'.$this->player->getId());
        ApiSession::clearForTest();

        parent::tearDown();
    }

    #[Test]
    public function id_myid_uuidのどれからでもdtoを引ける(): void
    {
        foreach ([
            $this->adapter->selectById($this->player->getId()),
            $this->adapter->selectByMyId('ADPT0001'),
            $this->adapter->selectByUuid('adapter-uuid-1'),
        ] as $dto) {
            $this->assertInstanceOf(Player::class, $dto);
            $this->assertSame($this->player->getId(), $dto->getId());
            $this->assertSame('Adapter One', $dto->getName());
            $this->assertSame(3, $dto->getLevel());
            $this->assertSame(120, $dto->getLevelExp());
        }
    }

    #[Test]
    public function 存在しない値はnullを返す(): void
    {
        $this->assertNull($this->adapter->selectById($this->nonExistentId('sys_player')));
        $this->assertNull($this->adapter->selectByMyId('NOSUCH99'));
        $this->assertNull($this->adapter->selectByUuid('no-such-uuid'));
        $this->assertNull($this->adapter->selectVipInfoById($this->nonExistentId('sys_player')));
    }

    #[Test]
    public function persistはdtoの名前とレベルと経験値を行に反映する(): void
    {
        $dto = $this->adapter->selectById($this->player->getId());
        $dto->setName('Renamed');
        $dto->setLevel(9);
        $dto->setLevelExp(777);

        $this->adapter->persist($dto);
        $this->flushQueue();

        $this->assertDatabaseHas('sys_player', [
            'id' => $this->player->getId(),
            'name' => 'Renamed',
            'level' => 9,
            'level_exp' => 777,
        ], 'system');
    }

    #[Test]
    public function persistは行が無ければ何も積まない(): void
    {
        $dto = $this->adapter->selectById($this->player->getId());
        $missing = new Player(
            id: $this->nonExistentId('sys_player'),
            uuid: 'x',
            myId: 'x',
            name: 'x',
            level: 1,
            levelExp: 0,
            createdAt: $dto->getCreatedAt(),
            updatedAt: $dto->getUpdatedAt(),
        );

        $this->adapter->persist($missing);

        $this->assertSame([], $this->sysPlayerRepository->getQueuedModels());
    }

    #[Test]
    public function vi_p情報をdtoで引き_変更を反映できる(): void
    {
        $vip = $this->adapter->selectVipInfoById($this->player->getId());

        $this->assertInstanceOf(PlayerVip::class, $vip);
        $this->assertSame(4_000_100, $vip->getVipPoint());

        $vip->setVipPoint(4_000_500);
        $this->adapter->persistVipInfo($vip);
        $this->flushQueue();

        $this->assertDatabaseHas('sys_player', [
            'id' => $this->player->getId(),
            'vip_point' => 4_000_500,
        ], 'system');
    }

    #[Test]
    public function persist_vip_infoは行が無ければ何も積まない(): void
    {
        $this->adapter->persistVipInfo(new PlayerVip($this->nonExistentId('sys_player'), 10, 0.0));

        $this->assertSame([], $this->sysPlayerRepository->getQueuedModels());
    }

    #[Test]
    public function ポイント範囲検索はdtoの配列で多い順に返る(): void
    {
        SysPlayer::create([
            'uuid' => 'adapter-uuid-2',
            'my_id' => 'ADPT0002',
            'name' => 'Adapter Two',
            'vip_point' => 4_000_900,
        ]);

        $result = $this->adapter->selectByPointRange(4_000_000, 4_001_000);

        $this->assertSame([4_000_900, 4_000_100], array_map(fn (PlayerVip $v) => $v->getVipPoint(), $result));
    }

    #[Test]
    public function myidの存在確認とプレイヤー作成の即コミット(): void
    {
        $this->assertTrue($this->adapter->existsByMyId('ADPT0001'));
        $this->assertFalse($this->adapter->existsByMyId('NOSUCH99'));

        $created = $this->adapter->insertPlayerAndCommit();

        $this->assertNotNull($created->getId());
        $this->assertTrue($this->adapter->existsByMyId($created->getMyId()));
    }
}
