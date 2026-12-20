<?php

namespace Tests\Feature\Seeders;

use Database\Seeders\LogUnitSeeder;
use Database\Seeders\MstUnitSeeder;
use Database\Seeders\TrxItemSeeder;
use Database\Seeders\TrxPlayerSeeder;
use Database\Seeders\TrxUnitSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * Trx / Log 系のシーダーが、シャード数に従って全シャードを走査することのテスト。
 *
 * 以前は TrxUnitSeeder / TrxItemSeeder / LogUnitSeeder が ['shard1', 'shard2'] をハードコードし、
 * TrxPlayerSeeder も 2 件固定の config('sharding.transaction.nodes') を見ていたため、
 * DB_SHARD_COUNT=3 の環境で shard3 のプレイヤーが対象外だった。
 * 今は config('database.pitr.active_shard_connections')（DB_SHARD_COUNT から作られる一覧。
 * ShardAssignmentService と同じ）を見る。
 *
 * テストの環境は 2 シャード固定（phpunit.xml）で、ローカルにも CI にも db-shard3 が無い（ホスト名を解決できない）。
 * そこで config を差し替えて 3 シャードにし、shard3 は shard2 と同じホスト・DB を指すエイリアスにする。
 * 物理 DB は shard2 と共有になるので、「shard3 の接続名が走査された・書かれた」ことは
 * DB::listen で実行されたクエリの接続名から確かめ、作った行は tearDown で消す。
 *
 * シーダーは truncate する（暗黙コミット）ので、トランザクションで包まず、触る行は tearDown で消す。
 */
class ShardSeedersTest extends TestCase
{
    use RefreshMultipleDatabases;

    /** 3 つ目のシャードに割り当てるプレイヤー（他のテストの ID と衝突しない値） */
    private const PLAYER_ID = 9301;

    /** 回帰テストが前回の行を入れる表。seed が見つける表（TrxPlayerSeeder::playerTables）に全部含まれることも確かめる */
    private const STALE_PLAYER_TABLES = [
        'trx_player_sns',
        'trx_player',
        'trx_stamina',
        'trx_diamond',
        'trx_wallet',
        'trx_wallet_balance',
        'trx_diamond_balance',
        'trx_in_app_purchase',
        'trx_in_app_purchase_effect',
    ];

    public function beginDatabaseTransaction(): void
    {
        // シーダーの truncate が暗黙コミットになるため、自動ラップしない
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanUp();
        $this->enableThreeShards();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        DB::purge('shard3');

        parent::tearDown();
    }

    #[Test]
    public function 既定は2シャードで_3シャードにすると全シーダーが3本の接続を走査する(): void
    {
        // 期待: 3 シャードの設定では 4 つのシーダーとも shard1〜shard3 を使う（ハードコードの 2 本ではない）
        foreach ([TrxUnitSeeder::class, TrxItemSeeder::class, TrxPlayerSeeder::class, LogUnitSeeder::class] as $class) {
            $this->assertSame(['shard1', 'shard2', 'shard3'], $this->shardConnectionsOf($class), $class);
        }

        // 操作: 2 シャードの設定に戻す
        config(['database.pitr.active_shard_connections' => ['shard1', 'shard2']]);

        // 期待: 設定に従って 2 本になる（DB_SHARD_COUNT に従う）
        foreach ([TrxUnitSeeder::class, TrxItemSeeder::class, TrxPlayerSeeder::class, LogUnitSeeder::class] as $class) {
            $this->assertSame(['shard1', 'shard2'], $this->shardConnectionsOf($class), $class);
        }
    }

    #[Test]
    public function trx_unit_seederは3つ目のシャードのプレイヤーにもユニットを入れ_2回流しても積み上がらない(): void
    {
        // 前提: ユニットのマスターと、shard3 に割り当てたプレイヤー
        $this->seed(MstUnitSeeder::class);
        $this->assignPlayerToNode3();

        // 操作: 2 回流す（接続ごとの insert を記録する）
        $inserted = $this->listenInsertConnections('trx_unit');
        $this->seed(TrxUnitSeeder::class);
        $first = DB::connection('shard3')->table('trx_unit')->where('sys_player_id', self::PLAYER_ID)->count();
        $this->seed(TrxUnitSeeder::class);
        $second = DB::connection('shard3')->table('trx_unit')->where('sys_player_id', self::PLAYER_ID)->count();

        // 期待: shard3 の接続へ書き込まれ（以前は shard1 / shard2 だけ）、ユニットが入る（1 人 3〜8 個）。2 回目は truncate されて作り直しになり、積み上がらない
        $this->assertContains('shard3', $inserted->getArrayCopy());
        $this->assertGreaterThanOrEqual(3, $first);
        $this->assertLessThanOrEqual(8, $first);
        $this->assertGreaterThanOrEqual(3, $second);
        $this->assertLessThanOrEqual(8, $second);
        $this->assertSame(1, (int) DB::connection('shard3')->table('trx_unit')->min('id'));
    }

    #[Test]
    public function trx_player_seederは前回のsign_upが残したプレイヤー単位のtrx行を全部消し_作り直したsys_playerと衝突させない(): void
    {
        // 前提: プレイヤーを shard3（shard2 と同じ DB）に割り当て、前回の sign_up・購入が残した行を全表に置く
        $this->assignPlayerToNode3();
        $this->insertStalePlayerRows();

        // 操作: seed を流す（sys_player は作り直し、shard 側のプレイヤー単位の表も空にする）
        $this->seed(TrxPlayerSeeder::class);

        // 期待: 見つけた全表（sys_player_id を持つ trx_*）が、seed の後に 0 件になる。
        // 例外は seed が作り直す trx_player・trx_player_sns（次の 2 行で、残した印が消えたことを確かめる）
        $found = TrxPlayerSeeder::playerTables('shard2');
        foreach (self::STALE_PLAYER_TABLES as $table) {
            $this->assertContains($table, $found, 'seed が見つける表に含まれる: '.$table);
        }
        foreach (array_diff($found, ['trx_player', 'trx_player_sns']) as $table) {
            $this->assertSame(0, DB::connection('shard2')->table($table)->where('sys_player_id', self::PLAYER_ID)->count(), $table);
        }
        // 期待: seed が作り直す表（trx_player・trx_player_sns）は、残した印の行が消え、seed の行に置き換わる
        $this->assertSame(0, DB::connection('shard2')->table('trx_player')->where('sys_player_id', self::PLAYER_ID)->where('is_delete', true)->count(), 'trx_player');
        $this->assertSame(0, DB::connection('shard2')->table('trx_player_sns')->where('sys_player_id', self::PLAYER_ID)->where('sns_user_id', 'stale')->count(), 'trx_player_sns');

        // 期待: 同じ ID で sign_up と同じ INSERT を入れられる（主キーの衝突が起きない）
        DB::connection('shard2')->table('trx_stamina')->insert([
            'sys_player_id' => self::PLAYER_ID,
            'type' => 'normal',
            'current_stamina' => 50,
            'last_recovery_at' => '2026-12-19 00:00:00',
            'recovery_rate_multiplier' => 1,
        ]);
        $this->assertSame(1, DB::connection('shard2')->table('trx_stamina')->where('sys_player_id', self::PLAYER_ID)->count());
    }

    #[Test]
    public function log_unit_seederは3つ目のシャードのユニットを持つプレイヤーのログを作り_2回流しても増えない(): void
    {
        // 前提: ユニットは（shard3 のエイリアス先の）shard2 側の DB にあり、アクセスログ（shard 接続）にそのプレイヤーの行がある
        $this->seed(MstUnitSeeder::class);
        $mstUnitId = (string) DB::connection('master')->table('mst_unit')->value('id');
        DB::connection('shard2')->table('trx_unit')->insert([
            'sys_player_id' => self::PLAYER_ID,
            'mst_unit_id' => $mstUnitId,
            'grade' => 1,
            'level' => 1,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
        DB::connection('shard1')->table('log_action_api_access')->insert([
            'unique_request_id' => 'shard3-request-1',
            'sys_player_id' => self::PLAYER_ID,
            'method' => 'POST',
            'endpoint' => '/api/quest/complete',
            'status_code' => 200,
            'system_at' => '2026-01-01 00:00:00',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        // 操作: 2 回流す（trx_unit を読んだ接続を記録する）
        $selected = $this->listenSelectConnections('trx_unit');
        $this->seed(LogUnitSeeder::class);
        $first = $this->unitLogCount();
        $this->seed(LogUnitSeeder::class);

        // 期待: shard3 の接続も走査してユニットを見つけ、ログが入る。2 回流しても同じ件数
        $this->assertContains('shard3', $selected->getArrayCopy());
        $this->assertSame(1, $first);
        $this->assertSame($first, $this->unitLogCount());
    }

    /** 3 シャードの設定にし、shard2 のエイリアスの shard3 を用意する */
    private function enableThreeShards(): void
    {
        // shard3 は shard2 と同じホスト・DB を指すエイリアス（db-shard3 が無いローカル・CI でも名前解決が要らない）
        config([
            'database.pitr.active_shard_connections' => ['shard1', 'shard2', 'shard3'],
            'database.connections.shard3' => config('database.connections.shard2'),
        ]);
        DB::purge('shard3');
    }

    /**
     * 指定テーブルへの insert を実行した接続名を記録する。
     *
     * @return \ArrayObject<int, string>
     */
    private function listenInsertConnections(string $table): \ArrayObject
    {
        return $this->listenQueries("insert into `{$table}`");
    }

    /**
     * 指定テーブルを select した接続名を記録する。
     *
     * @return \ArrayObject<int, string>
     */
    private function listenSelectConnections(string $table): \ArrayObject
    {
        return $this->listenQueries('select', "from `{$table}`");
    }

    /**
     * SQL に全部の断片を含むクエリの接続名を記録する。
     *
     * @return \ArrayObject<int, string>
     */
    private function listenQueries(string ...$fragments): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $names */
        $names = new \ArrayObject;
        DB::listen(function ($query) use ($names, $fragments): void {
            foreach ($fragments as $fragment) {
                if (! str_contains($query->sql, $fragment)) {
                    return;
                }
            }
            $names->append($query->connectionName);
        });

        return $names;
    }

    /** プレイヤー 1 人を作り、sys_sharding_node の node_no=3 に割り当てる */
    private function assignPlayerToNode3(): void
    {
        $shardingId = DB::connection('system')->table('sys_sharding')->where('name', 'trx_sharding')->value('id');
        if (! $shardingId) {
            $shardingId = DB::connection('system')->table('sys_sharding')->insertGetId([
                'name' => 'trx_sharding',
                'target' => 'transaction',
                'strategy' => 'hash',
                'sharding_key' => 'player_id',
                'node_count' => 3,
                'is_active' => true,
                'description' => 'Test sharding',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $nodeId = DB::connection('system')->table('sys_sharding_node')->insertGetId([
            'sys_sharding_id' => $shardingId,
            'node_name' => 'node3-seeder-test',
            'node_no' => 3,
            'weight' => 100,
            'status' => 'active',
            'is_writable' => true,
            'is_readable' => true,
            'max_connections' => 10000,
            'current_player_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::connection('system')->table('sys_player')->insert([
            'id' => self::PLAYER_ID,
            'uuid' => 'shard3-uuid-'.self::PLAYER_ID,
            'my_id' => 'SHARD3',
            'name' => 'Shard3 Player',
            'vip_point' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::connection('system')->table('sys_sharding_node_player')->insert([
            'sys_player_id' => self::PLAYER_ID,
            'sys_sharding_node_id' => $nodeId,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * シーダーが使う接続名の一覧（protected の shardConnections() を呼ぶ）。
     *
     * @param  class-string  $class
     * @return list<string>
     */
    private function shardConnectionsOf(string $class): array
    {
        $method = new ReflectionMethod($class, 'shardConnections');

        /** @var list<string> */
        return $method->invoke(new $class);
    }

    private function unitLogCount(): int
    {
        return DB::connection('shard1')->table('log_action_unit_levelup')
            ->where('sys_player_id', self::PLAYER_ID)->count();
    }

    /** 前回の sign_up・購入が残した想定の行を、プレイヤー単位の表に 1 行ずつ入れる（shard2 = shard3） */
    private function insertStalePlayerRows(): void
    {
        $connection = DB::connection('shard2');
        // seed は trx_player・trx_player_sns を作り直す（プレイヤーごとに 1 行）ので、残した行は印（is_delete・sns_user_id）で見分ける
        $connection->table('trx_player')->insert(['sys_player_id' => self::PLAYER_ID, 'is_delete' => true]);
        $connection->table('trx_player_sns')->insert(['sys_player_id' => self::PLAYER_ID, 'sns_type' => 'google', 'sns_user_id' => 'stale', 'auth' => 'stale']);
        $connection->table('trx_stamina')->insert([
            'sys_player_id' => self::PLAYER_ID,
            'type' => 'normal',
            'current_stamina' => 50,
            'last_recovery_at' => '2026-12-01 00:00:00',
            'recovery_rate_multiplier' => 1,
        ]);
        $connection->table('trx_diamond')->insert(['sys_player_id' => self::PLAYER_ID, 'platform' => 'Google', 'paid_amount' => 100]);
        $connection->table('trx_wallet')->insert(['sys_player_id' => self::PLAYER_ID, 'mst_item_id' => 'gold', 'free_amount' => 10, 'paid_amount' => 0]);
        $connection->table('trx_wallet_balance')->insert([
            'sys_player_id' => self::PLAYER_ID,
            'mst_item_id' => 'gold',
            'is_paid' => false,
            'current_amount' => 10,
            'initial_amount' => 10,
        ]);
        $connection->table('trx_in_app_purchase')->insert([
            'sys_player_id' => self::PLAYER_ID,
            'billing_platform' => 'GooglePlay',
            'mst_in_app_purchase_id' => 'stale_pass',
            'transaction_id' => 'stale-txn-'.self::PLAYER_ID,
            'total_purchase_count' => 3,
            'purchase_count' => 1,
        ]);
        $connection->table('trx_in_app_purchase_effect')->insert([
            'sys_player_id' => self::PLAYER_ID,
            'mst_in_app_purchase_id' => 'stale_pass',
            'effect_type' => 'ad_skip',
            'value' => 1.00,
            'expires_at' => '2099-01-01 00:00:00',
        ]);
        $connection->table('trx_diamond_balance')->insert([
            'sys_player_id' => self::PLAYER_ID,
            'platform' => 'Google',
            'billing_platform' => 'GooglePlay',
            'current_amount' => 100,
            'purchase_amount' => 100,
            'unit_price' => 1.00,
        ]);
    }

    private function cleanUp(): void
    {
        DB::connection('shard1')->table('log_action_unit_levelup')->truncate();
        DB::connection('shard1')->table('log_action_api_access')->truncate();
        DB::connection('master')->table('mst_unit')->delete();
        // shard3 は shard2 のエイリアスなので、shard2 側のユニットを空にする（シーダーが truncate する表）
        DB::connection('shard2')->table('trx_unit')->truncate();
        // 回帰テストが入れるプレイヤー単位の行（shard3 は shard2 と同じ DB）。表は seed と同じ見つけ方で全部
        foreach (TrxPlayerSeeder::playerTables('shard2') as $table) {
            DB::connection('shard2')->table($table)->where('sys_player_id', self::PLAYER_ID)->delete();
        }

        DB::connection('system')->table('sys_sharding_node_player')->where('sys_player_id', self::PLAYER_ID)->delete();
        DB::connection('system')->table('sys_player')->where('id', self::PLAYER_ID)->delete();
        DB::connection('system')->table('sys_sharding_node')->where('node_name', 'node3-seeder-test')->delete();
    }
}
