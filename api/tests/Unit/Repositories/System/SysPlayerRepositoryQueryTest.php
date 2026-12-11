<?php

namespace Tests\Unit\Repositories\System;

use App\Models\System\SysPlayer;
use App\Persistence\ApiSession;
use App\Repositories\System\SysPlayerRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * SysPlayerRepository のセッション判定・行ロック・最終ログイン・VIP範囲検索のテスト
 *
 * 基本の検索と挿入は SysPlayerRepositoryTest。ここは自分／他人の読み分けと範囲検索を確かめる。
 * 行は RefreshMultipleDatabases のトランザクションで巻き戻る。
 */
class SysPlayerRepositoryQueryTest extends TestCase
{
    use RefreshMultipleDatabases;

    private SysPlayerRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new SysPlayerRepository;
    }

    /** useSessionPlayer で Redis に載せた接続名のキーを、失敗時も残さないための控え */
    private ?int $sessionPlayerId = null;

    protected function tearDown(): void
    {
        if ($this->sessionPlayerId !== null) {
            Cache::forget("shard:player:{$this->sessionPlayerId}");
        }
        ApiSession::clearForTest();

        parent::tearDown();
    }

    private function createPlayer(string $key, int $vipPoint = 0): SysPlayer
    {
        return SysPlayer::create([
            'uuid' => "query-uuid-{$key}",
            'my_id' => substr("Q{$key}000000", 0, 8),
            'name' => "Query {$key}",
            'level' => 1,
            'level_exp' => 0,
            'vip_point' => $vipPoint,
        ]);
    }

    #[Test]
    public function セッションのプレイヤーはキャッシュ経由で読み_他人はキャッシュに載せない(): void
    {
        $me = $this->createPlayer('me1');
        $other = $this->createPlayer('ot1');
        $this->sessionPlayerId = $me->getId();
        $this->useSessionPlayer($me->getId());
        Cache::forget('shard:player:'.$me->getId());

        $mine = $this->repository->selectById($me->getId());
        $this->assertSame($me->getId(), $mine?->getId());
        // キャッシュ経由なので同じインスタンスが返る
        $this->assertSame($mine, $this->repository->selectById($me->getId()));

        // 他人は毎回読み直す（別インスタンス）。見つかる値は正しい
        $first = $this->repository->selectById($other->getId());
        $second = $this->repository->selectById($other->getId());
        $this->assertSame($other->getId(), $first?->getId());
        $this->assertNotSame($first, $second);
    }

    #[Test]
    public function select_by_id_for_updateはトランザクション内で行を返す(): void
    {
        $player = $this->createPlayer('lk1');

        $found = $this->repository->selectByIdForUpdate($player->getId());

        $this->assertSame('Query lk1', $found?->getName());
        $this->assertNull($this->repository->selectByIdForUpdate($this->nonExistentId('sys_player')));
    }

    #[Test]
    public function update_last_login_atはキューに積みフラッシュ後に_d_bへ反映される(): void
    {
        $player = $this->createPlayer('ll1');

        $this->repository->updateLastLoginAt($player, new CarbonImmutable('2026-03-15 12:34:56'));
        $this->assertCount(1, $this->repository->getQueuedModels());
        $this->flushQueue();

        $this->assertDatabaseHas('sys_player', [
            'id' => $player->getId(),
            'last_login_at' => '2026-03-15 12:34:56',
        ], 'system');
    }

    #[Test]
    public function vi_pポイント範囲検索は下限以上を多い順に返し_上限とlimitで絞る(): void
    {
        $this->createPlayer('v1', 3_990_100);
        $this->createPlayer('v2', 3_990_300);
        $this->createPlayer('v3', 3_990_200);
        $this->createPlayer('v4', 3_989_000);

        $all = $this->repository->selectByVipPointRange(3_990_000, 3_990_999);
        $this->assertSame([3_990_300, 3_990_200, 3_990_100], $all->map(fn (SysPlayer $p) => $p->getVipPoint())->values()->all());

        $bounded = $this->repository->selectByVipPointRange(3_990_000, 3_990_200);
        $this->assertSame([3_990_200, 3_990_100], $bounded->map(fn (SysPlayer $p) => $p->getVipPoint())->values()->all());

        $limited = $this->repository->selectByVipPointRange(3_990_000, 3_990_999, 1);
        $this->assertSame([3_990_300], $limited->map(fn (SysPlayer $p) => $p->getVipPoint())->values()->all());
    }

    #[Test]
    public function vi_pポイント範囲検索の結果は更新キューに載らない(): void
    {
        $this->createPlayer('v5', 3_991_000);

        $this->repository->selectByVipPointRange(3_991_000);

        $this->assertSame([], $this->repository->getQueuedModels());
    }
}
