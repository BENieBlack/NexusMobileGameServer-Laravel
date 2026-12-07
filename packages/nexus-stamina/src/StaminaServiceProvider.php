<?php

namespace NexusStamina;

use Illuminate\Support\ServiceProvider;

/**
 * Stamina Service Provider
 */
class StaminaServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // マイグレーションをロード（動的シャーディング対応）
        // 注意: php artisan shard:migrate で全シャード（shard1, shard2, ...）に実行
        $baseDir = __DIR__.'/../database/migrations';

        // 各サブディレクトリを個別に読み込む
        foreach (['master', 'shard', 'system'] as $type) {
            $path = "{$baseDir}/{$type}";
            if (is_dir($path)) {
                $this->loadMigrationsFrom($path);
            }
        }
    }
}
