<?php

namespace NexusEvent;

use Illuminate\Support\ServiceProvider;

/**
 * EventServiceProvider
 *
 * イベント基盤パッケージのサービスプロバイダー
 *
 * 提供機能:
 * - Constants: EventContentType / EventPhase
 * - DataTransferObjects: Event / EventContent
 * - ValueObjects: ContentPeriod
 * - Contracts: EventMasterRepositoryInterface
 * - Services: EventService / EventPeriodResolver
 *
 * Repository の実装はアプリケーション側で束縛する。
 */
class EventServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // shard（trx と log のテーブル）はシャードごとに流す（shard:migrate）、mst は通常のmigrate
        foreach (['master', 'shard'] as $type) {
            $path = __DIR__."/../database/migrations/{$type}";

            if (is_dir($path)) {
                $this->loadMigrationsFrom($path);
            }
        }
    }
}
