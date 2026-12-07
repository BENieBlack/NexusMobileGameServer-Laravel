<?php

namespace Nexus\Core\Pitr\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Nexus\Core\Pitr\Logger\ShardMapper;
use Nexus\Core\Pitr\Support\ShardMigrationPaths;

/**
 * ShardMigrateCommand
 *
 * すべてのシャード（shard1, shard2, ...）に対してマイグレーションを実行
 * trx と log は同じシャードDBに同居しているので、両方のテーブルをこの1回で作る
 * 動的シャーディング対応（DB_SHARD_COUNTに応じてshard1, shard2, ...に実行）
 */
class ShardMigrateCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shard:migrate 
                            {--fresh : Drop all tables on each shard and re-run every migration}
                            {--force : Force the operation to run when in production}
                            {--seed : Indicates if the seed task should be re-run}
                            {--step : Force the migrations to be run so they can be rolled back individually}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Run shard (trx and log tables) migrations on all shards dynamically';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $shardConnections = ShardMapper::allShardConnections();

        // パスはpackages/を走査して集める（パッケージを増やしても直さなくてよい）
        $trxMigrationPaths = ShardMigrationPaths::find();

        $shardCount = count($shardConnections);
        $shardList = implode(', ', $shardConnections);

        $this->info("Running shard migrations on all {$shardCount} shards...");
        $this->info("Target shards: {$shardList}");
        $this->info('Migration paths: '.implode(', ', $trxMigrationPaths));
        $this->newLine();

        foreach ($shardConnections as $shardConnection) {
            $this->info("📦 Migrating shard: {$shardConnection}");

            $options = [
                '--database' => $shardConnection,
                '--path' => $trxMigrationPaths,
            ];

            if ($this->option('force')) {
                $options['--force'] = true;
            }

            if ($this->option('seed')) {
                $options['--seed'] = true;
            }

            if ($this->option('step')) {
                $options['--step'] = true;
            }

            // シャードのマイグレーション実行（shardサブディレクトリ。trx と log のテーブルを含む）
            // --fresh はシャードの全テーブルを落としてから流し直す。
            // 既存マイグレーションを書き換えたときはこちらでないと反映されない
            $migrateCommand = $this->option('fresh') ? 'migrate:fresh' : 'migrate';

            $exitCode = Artisan::call($migrateCommand, $options, $this->getOutput());

            if ($exitCode !== 0) {
                $this->error("❌ Migration failed for {$shardConnection}");

                return self::FAILURE;
            }

            $this->info("✅ Migration completed for {$shardConnection}");
            $this->newLine();
        }

        $this->info('🎉 All shard migrations completed successfully!');

        return self::SUCCESS;
    }
}
