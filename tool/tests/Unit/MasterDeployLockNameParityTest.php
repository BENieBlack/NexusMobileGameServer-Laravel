<?php

namespace Tests\Unit;

use App\Services\MasterDeployLock;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * tool の MasterDeployLock と、api 側（packages/nexus-core の MasterDeployLock。`mst:migrate-versions` が使う）が
 * 同じロック名を作ることを確かめる。tool は packages を使わないので、api 側のファイルを読み込んで比べる
 * （docker では ./packages を /var/www/packages に mount している）。設計: docs/design/master-distribution/db.md 4.8
 */
class MasterDeployLockNameParityTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function sysDatabaseNames(): array
    {
        return [
            '短い名前' => ['nexus-local-system'],
            '64 文字を超える名前' => [str_repeat('s', 60)],
            '境目（接頭辞込みで 64 文字ちょうど）' => [str_repeat('s', 44)],
            '境目（65 文字）' => [str_repeat('s', 45)],
        ];
    }

    #[Test]
    #[DataProvider('sysDatabaseNames')]
    public function tool_と_api_側のロック名が一致する(string $sysDatabase): void
    {
        $path = dirname(__DIR__, 3).'/packages/nexus-core/src/MasterDeploy/MasterDeployLock.php';
        $this->assertFileExists($path, 'api 側の MasterDeployLock が読めない（docker では ./packages を /var/www/packages に mount している）');
        require_once $path;
        $apiClass = 'Nexus\\Core\\MasterDeploy\\MasterDeployLock';

        // 接続は実際には開かない（getDatabaseName は設定の値を返すだけ）
        Config::set('database.connections.system', ['driver' => 'mysql', 'host' => 'localhost', 'database' => $sysDatabase, 'prefix' => '']);
        DB::purge('system');

        $this->assertSame((new MasterDeployLock)->name(), (new $apiClass)->name());
        $this->assertLessThanOrEqual(64, strlen((new $apiClass)->name()));
    }
}
