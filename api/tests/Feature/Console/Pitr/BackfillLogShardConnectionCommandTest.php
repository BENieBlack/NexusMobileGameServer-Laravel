<?php

namespace Tests\Feature\Console\Pitr;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * pitr:backfill-log-shard-connection のテスト
 *
 * 絞り込み設計（docs/design/write-transaction-shard-narrowing.md）5.4節の改定で決めた、
 * log_change_trx の shard_connection バックフィルを確かめる。
 * - 物理的な保存先と違う shard のプレイヤーの行は、正しい shard の DB へ移す
 * - 物理的な保存先は合っているが shard_connection 列だけが古い（shard1 固定・trx1 名残）行は、列だけ補正する
 * - sys_sharding_node_player に割り当てが無い行は、移動・補正せずスキップする（安全側）
 * - dry-run では書き換えない。2 回実行しても結果が変わらない（冪等）
 *
 * --player-id で対象を絞れるので、他のテスト・既存データの影響を受けずに件数を確認できる。
 */
class BackfillLogShardConnectionCommandTest extends TestCase
{
    use RefreshMultipleDatabases;

    #[Test]
    public function 別のshardのプレイヤーの行は正しいshardへ移す(): void
    {
        // 絞り込み以前の実装のせいで、shard2 に割り当てたプレイヤーの行が
        // 物理的に shard1 の log_change_trx に shard_connection='shard1' で残っている状態を再現する
        $sysPlayerId = $this->makeAssignedPlayer(2);
        $logId = $this->insertLogRow('shard1', $sysPlayerId, 'shard1');

        $this->artisan('pitr:backfill-log-shard-connection', ['--player-id' => $sysPlayerId])
            ->expectsOutputToContain('shard_connection のみ補正: 0 件')
            ->expectsOutputToContain('行を移動: 1 件')
            ->expectsOutputToContain('shard1 -> shard2: 1 件')
            ->assertExitCode(0);

        $this->assertNull(
            DB::connection('shard1')->table('log_change_trx')->where('id', $logId)->first(),
            '移した元の行は消えていないといけない'
        );

        $moved = DB::connection('shard2')->table('log_change_trx')->where('id', $logId)->first();
        $this->assertNotNull($moved, '正しいshardへ移っていない');
        $this->assertSame('shard2', $moved->shard_connection);
        $this->assertSame($sysPlayerId, (int) $moved->sys_player_id);
    }

    #[Test]
    public function 保存先は合っているがshard_connection列だけ古い行は列だけ補正する(): void
    {
        // shard1 に割り当てたプレイヤーの行が、物理的にも shard1 にあり、
        // shard_connection だけ改名前の接続名 trx1 のまま残っている状態を再現する
        $sysPlayerId = $this->makeAssignedPlayer(1);
        $logId = $this->insertLogRow('shard1', $sysPlayerId, 'trx1');

        $this->artisan('pitr:backfill-log-shard-connection', ['--player-id' => $sysPlayerId])
            ->expectsOutputToContain('shard_connection のみ補正: 1 件')
            ->expectsOutputToContain('行を移動: 0 件')
            ->assertExitCode(0);

        $row = DB::connection('shard1')->table('log_change_trx')->where('id', $logId)->first();
        $this->assertNotNull($row, '行が消えてはいけない（同じshardなのでUPDATEのみ）');
        $this->assertSame('shard1', $row->shard_connection);
    }

    #[Test]
    public function 既に正しい行は変更しない(): void
    {
        $sysPlayerId = $this->makeAssignedPlayer(2);
        $logId = $this->insertLogRow('shard2', $sysPlayerId, 'shard2');

        $this->artisan('pitr:backfill-log-shard-connection', ['--player-id' => $sysPlayerId])
            ->expectsOutputToContain('shard_connection のみ補正: 0 件')
            ->expectsOutputToContain('行を移動: 0 件')
            ->expectsOutputToContain('既に正しい: 1 件')
            ->assertExitCode(0);

        $row = DB::connection('shard2')->table('log_change_trx')->where('id', $logId)->first();
        $this->assertNotNull($row);
        $this->assertSame('shard2', $row->shard_connection);
    }

    #[Test]
    public function 割り当てが見つからない行はスキップする(): void
    {
        $unassignedPlayerId = $this->nonExistentSysPlayerId();
        $logId = $this->insertLogRow('shard1', $unassignedPlayerId, 'shard1');

        $this->artisan('pitr:backfill-log-shard-connection', ['--player-id' => $unassignedPlayerId])
            ->expectsOutputToContain('スキップ: 1 件')
            ->assertExitCode(0);

        $row = DB::connection('shard1')->table('log_change_trx')->where('id', $logId)->first();
        $this->assertNotNull($row, 'スキップした行は消えてはいけない');
        $this->assertSame('shard1', $row->shard_connection, 'スキップした行は書き換えてはいけない');
    }

    #[Test]
    public function dry_runでは書き換えない(): void
    {
        $sysPlayerId = $this->makeAssignedPlayer(2);
        $logId = $this->insertLogRow('shard1', $sysPlayerId, 'shard1');

        $this->artisan('pitr:backfill-log-shard-connection', ['--player-id' => $sysPlayerId, '--dry-run' => true])
            ->expectsOutputToContain('[DRY RUN モード]')
            ->expectsOutputToContain('行を移動: 1 件')
            ->assertExitCode(0);

        $row = DB::connection('shard1')->table('log_change_trx')->where('id', $logId)->first();
        $this->assertNotNull($row, 'dry-runでは元の行を消してはいけない');
        $this->assertSame('shard1', $row->shard_connection, 'dry-runでは書き換えてはいけない');
        $this->assertNull(DB::connection('shard2')->table('log_change_trx')->where('id', $logId)->first());
    }

    #[Test]
    public function 再実行しても結果が変わらない(): void
    {
        $sysPlayerId = $this->makeAssignedPlayer(2);
        $logId = $this->insertLogRow('shard1', $sysPlayerId, 'shard1');

        $this->artisan('pitr:backfill-log-shard-connection', ['--player-id' => $sysPlayerId])->assertExitCode(0);

        // 1回目で移動済みのはず
        $moved = DB::connection('shard2')->table('log_change_trx')->where('id', $logId)->first();
        $this->assertNotNull($moved);

        $this->artisan('pitr:backfill-log-shard-connection', ['--player-id' => $sysPlayerId])
            ->expectsOutputToContain('shard_connection のみ補正: 0 件')
            ->expectsOutputToContain('行を移動: 0 件')
            ->assertExitCode(0);

        $this->assertSame(
            1,
            DB::connection('shard2')->table('log_change_trx')->where('id', $logId)->count(),
            '2回目の実行で行が重複してはいけない'
        );
        $this->assertNull(DB::connection('shard1')->table('log_change_trx')->where('id', $logId)->first());
    }

    #[Test]
    public function chunkに不正な値を渡すと失敗する(): void
    {
        $this->artisan('pitr:backfill-log-shard-connection', ['--chunk' => '0'])
            ->assertExitCode(1);
    }

    /**
     * 指定ノードに割り当て済みのプレイヤーを作る
     */
    private function makeAssignedPlayer(int $nodeNo): int
    {
        $sysPlayerId = DB::connection('system')->table('sys_player')->insertGetId([
            'uuid' => 'backfill-log-'.uniqid(),
            'my_id' => substr(uniqid(), -8),
            'name' => 'backfill-log',
            'level' => 1,
            'level_exp' => 0,
        ]);

        $this->assignShard($sysPlayerId, $nodeNo);

        return $sysPlayerId;
    }

    /**
     * log_change_trx に、指定した shard_connection 値を持つ行を 1 行差す
     */
    private function insertLogRow(string $connection, int $sysPlayerId, string $shardConnection): string
    {
        $id = (string) Str::uuid();

        DB::connection($connection)->table('log_change_trx')->insert([
            'id' => $id,
            'unique_request_id' => 'backfill-test-'.Str::random(8),
            'sys_player_id' => $sysPlayerId,
            'shard_connection' => $shardConnection,
            'table_name' => 'trx_item',
            'operation' => 'INSERT',
            'before_data' => null,
            'after_data' => json_encode(['mst_item_id' => 'backfill_test_item']),
            'primary_key' => json_encode(['sys_player_id' => $sysPlayerId]),
            'system_at' => now(),
            'api_endpoint' => null,
            'stack_trace' => null,
        ]);

        return $id;
    }
}
