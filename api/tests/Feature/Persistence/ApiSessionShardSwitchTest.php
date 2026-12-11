<?php

namespace Tests\Feature\Persistence;

use App\Persistence\ApiSession;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * ApiSession の接続名（シャード）のキャッシュが、プレイヤーの切り替えで持ち越されないことを確かめる
 */
class ApiSessionShardSwitchTest extends TestCase
{
    use RefreshMultipleDatabases;

    /** @var array<int, int> */
    private array $playerIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        ApiSession::clearForTest();

        $first = $this->nonExistentId('sys_sharding_node_player', 'system', 'sys_player_id') + 100000;
        $this->playerIds = [$first, $first + 1];
        $this->assignShard($this->playerIds[0], 1);
        $this->assignShard($this->playerIds[1], 2);
    }

    protected function tearDown(): void
    {
        foreach ($this->playerIds as $playerId) {
            Cache::forget("shard:player:{$playerId}");
        }
        ApiSession::clearForTest();

        parent::tearDown();
    }

    #[Test]
    public function プレイヤーを差し替えると別シャードの接続名に切り替わる(): void
    {
        $session = new ApiSession($this->playerIds[0]);
        $this->assertSame('shard1', $session->resolveConnectionNameValue());

        $session->setPlayerIdInstance($this->playerIds[1]);

        $this->assertSame('shard2', $session->resolveConnectionNameValue());
    }

    #[Test]
    public function 元のプレイヤーに戻すと元のシャードの接続名に戻る(): void
    {
        $session = new ApiSession($this->playerIds[0]);
        $this->assertSame('shard1', $session->resolveConnectionNameValue());

        $session->setPlayerIdInstance($this->playerIds[1]);
        $this->assertSame('shard2', $session->resolveConnectionNameValue());

        $session->setPlayerIdInstance($this->playerIds[0]);
        $this->assertSame('shard1', $session->resolveConnectionNameValue());
    }

    #[Test]
    public function 同じプレイヤーを設定し直しても接続名のキャッシュは捨てない(): void
    {
        $session = new ApiSession($this->playerIds[0]);
        $this->assertSame('shard1', $session->resolveConnectionNameValue());

        // 割り当てを DB とキャッシュから消しても、同じプレイヤーなら解決済みの接続名を使い続ける（再解決しない）
        Cache::forget("shard:player:{$this->playerIds[0]}");
        \DB::connection('system')->table('sys_sharding_node_player')->where('sys_player_id', $this->playerIds[0])->delete();

        $session->setPlayerIdInstance($this->playerIds[0]);

        $this->assertSame('shard1', $session->resolveConnectionNameValue());
    }
}
