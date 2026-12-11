<?php

namespace Tests\Unit\Repositories\Shard;

use App\Models\Shard\LogVipPoint;
use App\Persistence\ApiSession;
use App\Repositories\Shard\LogVipPointRepository;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Repositories\Shard\_BaseLogRepository as CoreBaseLogRepository;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * _BaseLogRepository（nexus-core の基底と App 側の基底）のテスト
 *
 * 具象として LogVipPointRepository（App 側基底を継承）を使い、
 * nexus-core 単体の既定動作は匿名サブクラスで確かめる。
 * DB は RefreshMultipleDatabases のトランザクションで巻き戻る。
 */
class BaseLogRepositoryTest extends TestCase
{
    use RefreshMultipleDatabases;

    private int $playerId;

    private int $otherPlayerId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->playerId = $this->nonExistentId('sys_player') + 500;
        $this->otherPlayerId = $this->playerId + 1;
    }

    protected function tearDown(): void
    {
        foreach ([$this->playerId, $this->otherPlayerId] as $id) {
            \Cache::forget("shard:player:{$id}");
        }
        ApiSession::clearForTest();

        parent::tearDown();
    }

    private function insertLog(string $connection, int $sysPlayerId, string $requestId): int
    {
        return (int) DB::connection($connection)->table('log_action_vip_point_change')->insertGetId([
            'unique_request_id' => $requestId,
            'sys_player_id' => $sysPlayerId,
            'before_vip_level' => 0,
            'after_vip_level' => 1,
            'before_vip_point' => 0,
            'after_vip_point' => 10,
            'point_diff' => 10,
            'reason' => 'test',
            'system_at' => '2026-03-15 12:00:00',
        ]);
    }

    /**
     * nexus-core 基底を継承した最小の具象（プレイヤーIDは $player で与える）
     */
    private function coreRepository(?int $player): CoreBaseLogRepository
    {
        $repository = new class extends CoreBaseLogRepository
        {
            protected string $modelClass = LogVipPoint::class;

            public static ?int $player = null;

            protected static function hasSysPlayerId(): bool
            {
                return self::$player !== null;
            }

            protected static function getSysPlayerId(): int
            {
                return (int) self::$player;
            }

            public function exposeBaseGetSysPlayerId(): int
            {
                return parent::getSysPlayerId();
            }

            public function exposeBaseSetSysPlayerId(int $id): void
            {
                parent::setSysPlayerId($id);
            }

            public function exposeBaseHasSysPlayerId(): bool
            {
                return parent::hasSysPlayerId();
            }

            /** @return list<string> */
            public function exposeSelectKeys(): array
            {
                return $this->getSelectKeys();
            }
        };
        $repository::$player = $player;

        return $repository;
    }

    #[Test]
    public function core基底は割り当てシャードを解決できないとき退避先のshard1を返す(): void
    {
        $repository = $this->coreRepository(1);

        $this->assertSame('shard1', $repository->getConnection());
    }

    #[Test]
    public function core基底はset_connectionで明示した接続を返す(): void
    {
        $repository = $this->coreRepository(1);
        $repository->setConnection('shard3');

        $this->assertSame('shard3', $repository->getConnection());
    }

    #[Test]
    public function core基底のプレイヤー_i_d関連の既定実装は実装漏れを例外で知らせる(): void
    {
        $repository = $this->coreRepository(1);

        foreach (
            [
                'hasSysPlayerId' => fn () => $repository->exposeBaseHasSysPlayerId(),
                'getSysPlayerId' => fn () => $repository->exposeBaseGetSysPlayerId(),
                'setSysPlayerId' => fn () => $repository->exposeBaseSetSysPlayerId(1),
            ] as $name => $call
        ) {
            try {
                $call();
                $this->fail("{$name} が例外を投げなかった");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString("{$name}() must be implemented", $e->getMessage());
            }
        }
    }

    #[Test]
    public function core基底の絞り込みキーは既定でsys_player_idになる(): void
    {
        $this->assertSame(['sys_player_id'], $this->coreRepository(1)->exposeSelectKeys());
    }

    #[Test]
    public function core基底はプレイヤー_i_dが無ければ読み込みで例外を投げる(): void
    {
        $repository = $this->coreRepository(null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Player ID is not available');

        $repository->queryOrMemory();
    }

    #[Test]
    public function 自分のログだけを読みidをキーにして返す(): void
    {
        $this->useSessionPlayer($this->playerId);
        $mine = $this->insertLog('shard1', $this->playerId, 'req-mine');
        $this->insertLog('shard1', $this->otherPlayerId, 'req-other');

        $models = (new LogVipPointRepository)->queryOrMemory();

        $this->assertSame([$mine], $models->keys()->all());
        $this->assertSame('req-mine', $models->get($mine)?->getUniqueRequestId());
    }

    #[Test]
    public function 同じプレイヤーの2回目はキャッシュを返しforgetで取り直す(): void
    {
        $this->useSessionPlayer($this->playerId);
        $first = $this->insertLog('shard1', $this->playerId, 'req-1');
        $repository = new LogVipPointRepository;

        $this->assertSame([$first], $repository->queryOrMemory()->keys()->all());

        // 後から入った行は、キャッシュがある間は見えない
        $second = $this->insertLog('shard1', $this->playerId, 'req-2');
        $this->assertSame([$first], $repository->queryOrMemory()->keys()->all());

        $repository->forgetCachedModels();
        $this->assertSame([$first, $second], $repository->queryOrMemory()->keys()->all());
    }

    #[Test]
    public function 件数ゼロでもキャッシュとして扱い毎回問い合わせない(): void
    {
        $this->useSessionPlayer($this->playerId);
        $repository = new LogVipPointRepository;

        $this->assertCount(0, $repository->queryOrMemory());

        $this->insertLog('shard1', $this->playerId, 'req-late');
        $this->assertCount(0, $repository->queryOrMemory());
    }

    #[Test]
    public function プレイヤーが切り替わったらキャッシュを捨てて取り直す(): void
    {
        $this->useSessionPlayer($this->playerId);
        $mine = $this->insertLog('shard1', $this->playerId, 'req-mine');
        $other = $this->insertLog('shard1', $this->otherPlayerId, 'req-other');
        $repository = new LogVipPointRepository;
        $this->assertSame([$mine], $repository->queryOrMemory()->keys()->all());

        $this->useSessionPlayer($this->otherPlayerId);

        $this->assertSame([$other], $repository->queryOrMemory()->keys()->all());
    }

    #[Test]
    public function select_by_idは存在するログを返し無ければnullを返す(): void
    {
        $this->useSessionPlayer($this->playerId);
        $mine = $this->insertLog('shard1', $this->playerId, 'req-mine');
        $other = $this->insertLog('shard1', $this->otherPlayerId, 'req-other');
        $repository = new LogVipPointRepository;

        // キャッシュ前（queryOrMemory 経由）
        $this->assertSame('req-mine', $repository->selectById($mine)?->getUniqueRequestId());
        // キャッシュ後。他人のログは見えない
        $this->assertNull($repository->selectById($other));
        $this->assertNull($repository->selectById($this->nonExistentId('log_action_vip_point_change', 'shard1')));
    }

    #[Test]
    public function set_modelは上書きせず同じモデルでも積み増す(): void
    {
        $repository = new LogVipPointRepository;
        $model = new LogVipPoint(['unique_request_id' => 'req-a']);

        $repository->setModel($model);
        $repository->setModel($model);
        $repository->setModel(new LogVipPoint(['unique_request_id' => 'req-b']));

        $this->assertCount(3, $repository->getQueuedModels());
    }

    #[Test]
    public function 接続はログイン中プレイヤーの割り当てシャードに従う(): void
    {
        $this->useSessionPlayer($this->playerId, 2);

        $this->assertSame('shard2', (new LogVipPointRepository)->getConnection());
    }

    #[Test]
    public function セッションにプレイヤーが居なければ退避先のshard1になる(): void
    {
        ApiSession::clearForTest();

        $this->assertSame('shard1', (new LogVipPointRepository)->getConnection());
    }

    #[Test]
    public function set_connectionの明示はシャード解決より優先される(): void
    {
        $this->useSessionPlayer($this->playerId, 2);
        $repository = new LogVipPointRepository;
        $repository->setConnection('shard3');

        $this->assertSame('shard3', $repository->getConnection());
    }

    #[Test]
    public function 割り当てシャードの_d_bから読む(): void
    {
        $this->useSessionPlayer($this->playerId, 2);
        $inShard2 = $this->insertLog('shard2', $this->playerId, 'req-shard2');
        $this->insertLog('shard1', $this->playerId, 'req-shard1');

        $models = (new LogVipPointRepository)->queryOrMemory();

        $this->assertSame([$inShard2], $models->keys()->all());
    }

    #[Test]
    public function app基底のset_sys_player_idはセッションに反映される(): void
    {
        $repository = new class extends LogVipPointRepository
        {
            public function expose(int $id): void
            {
                self::setSysPlayerId($id);
            }
        };

        ApiSession::clearForTest();
        $repository->expose($this->playerId);

        $this->assertSame($this->playerId, ApiSession::getSysPlayerId());
    }
}
