<?php

namespace NexusAlbum;

use Illuminate\Support\ServiceProvider;

/**
 * AlbumServiceProvider
 *
 * アルバム（収集記録）パッケージのサービスプロバイダー
 *
 * 提供機能:
 * - Enums: AlbumContentType
 * - DataTransferObjects: AlbumEntry
 * - ValueObjects: AlbumProgress
 * - Repositories: AlbumEntryRepositoryInterface / AlbumCatalogRepositoryInterface
 * - Services: AlbumService
 *
 * Repositoryの実装はアプリケーション側で束縛する。
 */
class AlbumServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // shard（trx と log のテーブル）はシャードごとに流す（php artisan shard:migrate）、mst は通常のmigrate
        foreach (['shard', 'master'] as $type) {
            $path = __DIR__."/../database/migrations/{$type}";

            if (is_dir($path)) {
                $this->loadMigrationsFrom($path);
            }
        }
    }
}
