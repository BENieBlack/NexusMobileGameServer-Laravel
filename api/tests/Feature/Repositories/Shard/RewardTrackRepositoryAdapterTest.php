<?php

namespace Tests\Feature\Repositories\Shard;

use App\Repositories\Shard\RewardTrackRepositoryAdapter;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * RewardTrackRepositoryAdapter のテスト
 *
 * trx_reward_track（プレイヤー×トラックで 1 行）の読み書き。書き込みは呼んだ時点で実行され、
 * UnitOfWork を通らないため flush は不要。
 */
class RewardTrackRepositoryAdapterTest extends TestCase
{
    use RefreshMultipleDatabases;

    private int $sysPlayerId;

    private string $connection;

    private RewardTrackRepositoryAdapter $repository;

    protected function setUp(): void
    {
        parent::setUp();

        ClockUtility::setNow('2026-03-15 12:00:00');

        ['player' => $player] = $this->signUpPlayer();
        $this->sysPlayerId = $player->id;
        $this->connection = $this->playerConnection($this->sysPlayerId);

        $this->repository = new RewardTrackRepositoryAdapter;
    }

    #[Test]
    public function 行が無ければfind_by_player_and_trackはnullを返す(): void
    {
        $this->assertNull($this->repository->findByPlayerAndTrack($this->sysPlayerId, 'bp_none', $this->connection));
    }

    #[Test]
    public function upsert_progressは新規行を作り進捗を返す(): void
    {
        $track = $this->repository->upsertProgress($this->sysPlayerId, 'bp_a', 30, $this->connection);

        $this->assertSame($this->sysPlayerId, $track->getSysPlayerId());
        $this->assertSame('bp_a', $track->mstRewardTrackId);
        $this->assertSame(30, $track->currentProgress);
        $this->assertSame('2026-03-15 12:00:00', $track->createdAt);
    }

    #[Test]
    public function upsert_progressは既存行の進捗を上書きし行を増やさない(): void
    {
        $this->repository->upsertProgress($this->sysPlayerId, 'bp_a', 30, $this->connection);
        ClockUtility::setNow('2026-03-16 12:00:00');
        $track = $this->repository->upsertProgress($this->sysPlayerId, 'bp_a', 10, $this->connection);

        $this->assertSame(10, $track->currentProgress);
        $this->assertSame('2026-03-15 12:00:00', $track->createdAt);
        $this->assertSame('2026-03-16 12:00:00', $track->updatedAt);
        $this->assertCount(1, $this->repository->findAllByPlayer($this->sysPlayerId, $this->connection));
    }

    #[Test]
    public function add_progressは新規なら差分を初期値にし既存なら加算する(): void
    {
        $first = $this->repository->addProgress($this->sysPlayerId, 'bp_a', 5, $this->connection);
        $second = $this->repository->addProgress($this->sysPlayerId, 'bp_a', 7, $this->connection);

        $this->assertSame(5, $first->currentProgress);
        $this->assertSame(12, $second->currentProgress);
    }

    #[Test]
    public function find_all_by_playerは自分の未削除の行だけ返す(): void
    {
        ['player' => $other] = $this->signUpPlayer();
        $otherConnection = $this->playerConnection($other->id);

        $this->repository->upsertProgress($this->sysPlayerId, 'bp_a', 1, $this->connection);
        $this->repository->upsertProgress($this->sysPlayerId, 'bp_b', 2, $this->connection);
        $this->repository->upsertProgress($other->id, 'bp_a', 9, $otherConnection);

        DB::connection($this->connection)->table('trx_reward_track')
            ->where('sys_player_id', $this->sysPlayerId)
            ->where('mst_reward_track_id', 'bp_b')
            ->update(['is_delete' => true]);

        $all = $this->repository->findAllByPlayer($this->sysPlayerId, $this->connection);

        $this->assertCount(1, $all);
        $this->assertSame('bp_a', $all[0]->mstRewardTrackId);
        $this->assertNull($this->repository->findByPlayerAndTrack($this->sysPlayerId, 'bp_b', $this->connection));
    }
}
