<?php

namespace App\Providers;

use App\Services\MasterActivationService;
use App\Services\MasterArtifactPlacer;
use App\Services\MasterArtifactStore;
use App\Services\MasterArtifactVerifier;
use App\Services\MasterBuildRunner;
use App\Services\MasterCacheInvalidator;
use App\Services\MasterCancelScheduleService;
use App\Services\MasterCleanupService;
use App\Services\MasterDeployKeyPolicy;
use App\Services\MasterFinalizeRunner;
use App\Services\MasterImportRunner;
use App\Services\MasterResolveUnknownService;
use App\Services\MasterRollbackService;
use App\Services\MasterSysRegistrar;
use App\Services\MasterVersionDatabase;
use App\Services\MasterVersionDatabaseProvisioner;
use App\Services\MasterVersionRestorer;
use App\Support\S3WithoutAclDisk;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // コンストラクタが設定値を受け取るので、設定から作る（毎回作る。テストで config を差し替えても追従する）
        $this->app->bind(MasterDeployKeyPolicy::class, fn () => MasterDeployKeyPolicy::fromConfig());

        // コンストラクタの引数は全部省略可で、既定の部品を自分で作る。コンテナの自動解決に任せると、MasterCacheInvalidator の
        // `?Repository $cache` に既定のキャッシュストア（Redis とは限らない）が入ってしまうので、明示的に作る
        foreach ([
            MasterCacheInvalidator::class,
            MasterArtifactPlacer::class,
            MasterSysRegistrar::class,
            MasterBuildRunner::class,
            MasterImportRunner::class,
            MasterFinalizeRunner::class,
            MasterRollbackService::class,
            MasterCancelScheduleService::class,
            MasterCleanupService::class,
            MasterActivationService::class,
            MasterResolveUnknownService::class,
            MasterVersionDatabaseProvisioner::class,
        ] as $class) {
            $this->app->bind($class, fn () => new $class);
        }

        // 引数は必須（版の DB・provisioner・成果物の store・verifier）。操作の基底が既定で作るものと同じ組み立て
        $this->app->bind(MasterVersionRestorer::class, function (): MasterVersionRestorer {
            $databases = new MasterVersionDatabase;

            return new MasterVersionRestorer($databases, new MasterVersionDatabaseProvisioner($databases), new MasterArtifactStore, new MasterArtifactVerifier);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 成果物の書き込み側の s3 の disk は ACL を送らない（R24 の IAM の決定。api.md 15.2）
        Storage::extend(S3WithoutAclDisk::DRIVER, fn ($app, array $config) => S3WithoutAclDisk::create($app['filesystem'], $config));
    }
}
