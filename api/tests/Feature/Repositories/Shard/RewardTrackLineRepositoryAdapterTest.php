<?php

namespace Tests\Feature\Repositories\Shard;

use App\Repositories\Shard\RewardTrackLineRepositoryAdapter;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * RewardTrackLineRepositoryAdapter のテスト
 *
 * trx_reward_track_line（ライン解放状態）の読み書き。書き込みは呼んだ時点で実行される。
 */
class RewardTrackLineRepositoryAdapterTest extends TestCase
{
    use RefreshMultipleDatabases;

    private int $sysPlayerId;

    private string $connection;

    private RewardTrackLineRepositoryAdapter $repository;

    protected function setUp(): void
    {
        parent::setUp();

        ClockUtility::setNow('2026-03-15 12:00:00');

        ['player' => $player] = $this->signUpPlayer();
        $this->sysPlayerId = $player->id;
        $this->connection = $this->playerConnection($this->sysPlayerId);

        $this->repository = new RewardTrackLineRepositoryAdapter;
    }

    #[Test]
    public function insert_lineは行を作り_dt_oで返す(): void
    {
        $line = $this->repository->insertLine(
            $this->sysPlayerId,
            'line_paid',
            'iap_1',
            '2026-03-15 11:00:00',
            $this->connection
        );

        $this->assertSame($this->sysPlayerId, $line->getSysPlayerId());
        $this->assertSame('line_paid', $line->getMstRewardTrackLineId());
        $this->assertSame('iap_1', $line->getMstInAppPurchaseId());
        $this->assertSame('2026-03-15 11:00:00', $line->getPurchasedAt());
        $this->assertFalse($line->isDelete());
    }

    #[Test]
    public function has_lineは所持しているラインだけtrueを返す(): void
    {
        $this->repository->insertLine($this->sysPlayerId, 'line_paid', 'iap_1', '2026-03-15 11:00:00', $this->connection);

        $this->assertTrue($this->repository->hasLine($this->sysPlayerId, 'line_paid', $this->connection));
        $this->assertFalse($this->repository->hasLine($this->sysPlayerId, 'line_other', $this->connection));
    }

    #[Test]
    public function 論理削除されたラインは所持扱いにならない(): void
    {
        $this->repository->insertLine($this->sysPlayerId, 'line_paid', 'iap_1', '2026-03-15 11:00:00', $this->connection);
        DB::connection($this->connection)->table('trx_reward_track_line')
            ->where('sys_player_id', $this->sysPlayerId)
            ->update(['is_delete' => true]);

        $this->assertFalse($this->repository->hasLine($this->sysPlayerId, 'line_paid', $this->connection));
        $this->assertSame([], $this->repository->findAllByPlayer($this->sysPlayerId, $this->connection));
        $this->assertSame([], $this->repository->findOwnedLineIds($this->sysPlayerId, ['line_paid'], $this->connection));
    }

    #[Test]
    public function find_all_by_playerは自分のラインだけ返す(): void
    {
        ['player' => $other] = $this->signUpPlayer();
        $otherConnection = $this->playerConnection($other->id);

        $this->repository->insertLine($this->sysPlayerId, 'line_a', 'iap_1', '2026-03-15 11:00:00', $this->connection);
        $this->repository->insertLine($other->id, 'line_b', 'iap_2', '2026-03-15 11:00:00', $otherConnection);

        $all = $this->repository->findAllByPlayer($this->sysPlayerId, $this->connection);

        $this->assertCount(1, $all);
        $this->assertSame('line_a', $all[0]->getMstRewardTrackLineId());
    }

    #[Test]
    public function find_owned_line_idsは渡した_i_dのうち所持分だけ返す(): void
    {
        $this->repository->insertLine($this->sysPlayerId, 'line_a', 'iap_1', '2026-03-15 11:00:00', $this->connection);
        $this->repository->insertLine($this->sysPlayerId, 'line_b', 'iap_2', '2026-03-15 11:00:00', $this->connection);

        $owned = $this->repository->findOwnedLineIds($this->sysPlayerId, ['line_a', 'line_c'], $this->connection);

        $this->assertSame(['line_a'], $owned);
    }

    #[Test]
    public function find_owned_line_idsは空配列なら_d_bを引かず空を返す(): void
    {
        $this->assertSame([], $this->repository->findOwnedLineIds($this->sysPlayerId, [], $this->connection));
    }
}
