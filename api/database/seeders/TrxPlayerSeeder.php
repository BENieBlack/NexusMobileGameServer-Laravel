<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\UsesShardConnections;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TrxPlayerSeeder extends Seeder
{
    use UsesShardConnections;

    /**
     * seed のたびに shard 側から消す、プレイヤー単位の trx 表。
     * sign_up は trx_stamina を INSERT し、trx_diamond・trx_wallet は既存行に加算する。
     * 残った行が sys_player の採番し直しと衝突・二重加算するので、ここで空にする。
     */
    private const PLAYER_TABLES = [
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

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // config('sharding.transaction.nodes') は 2 件固定なので使わず、DB_SHARD_COUNT に従う一覧を使う
        $connections = $this->shardConnections();

        if (empty($connections)) {
            $this->command->error('⚠️  No shard connections configured (database.pitr.active_shard_connections)');

            return;
        }

        // sys_playerテーブルから全プレイヤーを取得
        $players = DB::connection('system')->table('sys_player')->get();

        if ($players->isEmpty()) {
            $this->command->warn('⚠️  TrxPlayerSeeder: No players found. Run SysPlayerSeeder first.');

            return;
        }

        // sys_sharding_node_playerからプレイヤーのシャード割り当てを取得
        $playerShardMap = DB::connection('system')
            ->table('sys_sharding_node_player')
            ->get()
            ->keyBy('sys_player_id');

        foreach ($connections as $connection) {
            // べき等性を確保するため、既存データを削除。
            // sys_player は SysPlayerSeeder で 1 から採番し直すので、同じ sys_player_id を持つ shard 側の行も
            // 残すと、次の sign_up が主キーで衝突する（trx_stamina などは sign_up が INSERT する）。
            foreach (self::PLAYER_TABLES as $table) {
                DB::connection($connection)->table($table)->truncate();
            }

            $this->command->info("Processing connection: {$connection}");
        }

        // シャード番号を取得
        $shardNodes = DB::connection('system')
            ->table('sys_sharding_node')
            ->pluck('node_no', 'id');

        // 動的に作成カウントを初期化
        $createdCounts = array_fill_keys($connections, 0);

        foreach ($players as $player) {
            // プレイヤーの割り当て先シャードを特定
            $shardAssignment = $playerShardMap[$player->id] ?? null;

            if (! $shardAssignment) {
                $this->command->warn("⚠️  Player {$player->id} has no shard assignment. Skipping.");

                continue;
            }

            $nodeNo = $shardNodes[$shardAssignment->sys_sharding_node_id] ?? null;

            if (! $nodeNo) {
                $this->command->warn("⚠️  Cannot find node_no for player {$player->id}. Skipping.");

                continue;
            }

            $connection = "shard{$nodeNo}";

            // trx_playerレコードを作成
            DB::connection($connection)->table('trx_player')->insert([
                'sys_player_id' => $player->id,
                'created_at' => $player->created_at,
                'updated_at' => $player->updated_at,
            ]);

            // 一部のプレイヤーにSNS連携情報を作成
            if (rand(0, 1) === 1) {
                $snsTypes = ['apple', 'google', 'x', 'facebook'];
                $selectedSns = $snsTypes[array_rand($snsTypes)];

                DB::connection($connection)->table('trx_player_sns')->insert([
                    'sys_player_id' => $player->id,
                    'sns_type' => $selectedSns,
                    'sns_user_id' => 'sns_'.$player->id.'_'.$selectedSns,
                    'auth' => hash('sha256', 'auth_'.$player->id),
                    'created_at' => now()->subDays(rand(1, 20)),
                    'updated_at' => now()->subDays(rand(0, 10)),
                ]);
            }

            $createdCounts[$connection]++;
        }

        $this->command->info('✅ TrxPlayerSeeder: Created player transaction data');

        // 動的に結果を表示
        foreach ($createdCounts as $connection => $count) {
            $this->command->info("   - {$connection}: {$count} players");
        }
    }
}
