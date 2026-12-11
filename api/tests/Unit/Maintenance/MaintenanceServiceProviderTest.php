<?php

namespace Tests\Unit\Maintenance;

use NexusMaintenance\Contracts\MaintenanceStorageInterface;
use NexusMaintenance\Infrastructure\Database\DatabaseMaintenanceStorage;
use NexusMaintenance\Infrastructure\DynamoDB\DynamoDBMaintenanceStorage;
use NexusMaintenance\Infrastructure\TableStore\TableStoreMaintenanceStorage;
use NexusMaintenance\MaintenanceServiceProvider;
use NexusMaintenance\Services\MaintenanceService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MaintenanceServiceProvider のドライバー切り替えのテスト
 *
 * TestCase が差し替えたメモリ実装のバインドを、プロバイダの register() で本来のものに戻して確かめる。
 * アプリケーションはテストごとに作り直されるため、他のテストには影響しない。
 */
class MaintenanceServiceProviderTest extends TestCase
{
    private function registerProvider(): void
    {
        (new MaintenanceServiceProvider($this->app))->register();
    }

    #[Test]
    public function databaseドライバーは_d_b実装をシングルトンで返す(): void
    {
        config([
            'maintenance.driver' => 'database',
            'maintenance.database' => ['connection' => 'system', 'table' => 'sys_maintenance'],
        ]);
        $this->registerProvider();

        $storage = $this->app->make(MaintenanceStorageInterface::class);

        $this->assertInstanceOf(DatabaseMaintenanceStorage::class, $storage);
        // シングルトンなので同じインスタンスを返す
        $this->assertSame($storage, $this->app->make(MaintenanceStorageInterface::class));
    }

    #[Test]
    public function 未対応のドライバーは名前付きの例外になる(): void
    {
        config(['maintenance.driver' => 'redis']);
        $this->registerProvider();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported maintenance driver: redis');

        $this->app->make(MaintenanceStorageInterface::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function dummyDynamoConfig(): array
    {
        return [
            'region' => 'ap-northeast-1',
            'table' => 'sys_maintenance',
            'primary_key' => 'SysMaintenance',
            'key' => 'dummy-key',
            'secret' => 'dummy-secret',
            'endpoint' => 'http://127.0.0.1:1',
        ];
    }

    #[Test]
    public function dynamodbドライバーは_dynamo_d_b実装を返す(): void
    {
        // クライアントの生成は通信しない。ダミーの設定だけで作れる
        config(['maintenance.driver' => 'dynamodb', 'maintenance.dynamodb' => $this->dummyDynamoConfig()]);
        $this->registerProvider();

        $this->assertInstanceOf(DynamoDBMaintenanceStorage::class, $this->app->make(MaintenanceStorageInterface::class));
    }

    #[Test]
    public function ドライバーがnullに上書きされていると未対応として例外になる(): void
    {
        // config('maintenance.driver', 'dynamodb') の既定は、キーがあって値がnullのときは効かない。
        // 設定ファイル側が既定を 'database' で持つため、既定の 'dynamodb' に落ちる経路は実際には無い
        config(['maintenance.driver' => null]);
        $this->registerProvider();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported maintenance driver: ');

        $this->app->make(MaintenanceStorageInterface::class);
    }

    #[Test]
    public function tablestoreドライバーは_table_store実装を返す(): void
    {
        config([
            'maintenance.driver' => 'tablestore',
            'maintenance.tablestore' => [
                'endpoint' => 'http://127.0.0.1:1',
                'instance' => 'dummy-instance',
                'table' => 'sys_maintenance',
                'primary_key' => 'SysMaintenance',
                'access_key_id' => 'dummy-id',
                'access_key_secret' => 'dummy-secret',
            ],
        ]);
        $this->registerProvider();

        $this->assertInstanceOf(TableStoreMaintenanceStorage::class, $this->app->make(MaintenanceStorageInterface::class));
    }

    #[Test]
    public function maintenance_serviceはストレージとキャッシュ設定を受けて作られシングルトンになる(): void
    {
        config([
            'maintenance.driver' => 'database',
            'maintenance.cache.ttl' => 5,
            'maintenance.cache.enabled' => false,
        ]);
        $this->registerProvider();

        $service = $this->app->make(MaintenanceService::class);

        $this->assertSame($service, $this->app->make(MaintenanceService::class));
        $this->assertInstanceOf(DatabaseMaintenanceStorage::class, $this->app->make(MaintenanceStorageInterface::class));

        $reflection = new \ReflectionClass($service);
        $this->assertSame(5, $reflection->getProperty('cacheTtl')->getValue($service));
        $this->assertFalse($reflection->getProperty('cacheEnabled')->getValue($service));
        $this->assertInstanceOf(
            DatabaseMaintenanceStorage::class,
            $reflection->getProperty('storage')->getValue($service)
        );
    }

    #[Test]
    public function registerは設定ファイルの既定値をマージする(): void
    {
        $this->registerProvider();

        $this->assertIsArray(config('maintenance.database'));
        $this->assertArrayHasKey('ttl', config('maintenance.cache'));
    }
}
