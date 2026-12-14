<?php

namespace Tests\Feature;

use App\Services\MasterSchemaInspector;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * tool の MasterSchemaInspector のスキーマ版の算出と、api 側（packages/nexus-core の MstSchemaFingerprint。
 * `mst:migrate-versions` が使う）の算出が、同じ DB に対して同じ値になることを確かめる。
 * tool は packages を使わないので、api 側のファイルを読み込んで比べる。実物の MySQL（db-core のテスト用 DB）に
 * 列の型・NULL 可・既定値・索引（複合・UNIQUE）を持つ表を作り、終わったら消す。設計: docs/design/master-distribution/db.md 4.4・4.8
 */
class MstSchemaFingerprintParityTest extends TestCase
{
    private const TABLES = ['mst_parity_a', 'mst_parity_b'];

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            DB::connection('master')->statement("DROP TABLE IF EXISTS `{$table}`");
        }
        parent::tearDown();
    }

    #[Test]
    public function 同じ_d_bに対して_tool_と_api_側の定義と指紋が一致する(): void
    {
        $path = dirname(__DIR__, 3).'/packages/nexus-core/src/MasterDeploy/MstSchemaFingerprint.php';
        $this->assertFileExists($path, 'api 側の MstSchemaFingerprint が読めない（docker では ./packages を /var/www/packages に mount している）');
        require_once $path;
        $apiClass = 'Nexus\\Core\\MasterDeploy\\MstSchemaFingerprint';

        $connection = DB::connection('master');
        $connection->statement('CREATE TABLE `mst_parity_a` (`deploy_key` BIGINT NOT NULL DEFAULT 2026010101, `id` VARCHAR(64) NOT NULL, `name` VARCHAR(255) NULL, `price` INT(11) NOT NULL DEFAULT 0, `rate` DECIMAL(10,2) NULL, `body` TEXT NULL, PRIMARY KEY (`id`), UNIQUE KEY `uq_name_price` (`name`, `price`), KEY `idx_price` (`price`))');
        $connection->statement('CREATE TABLE `mst_parity_b` (`id` VARCHAR(64) NOT NULL, `flag` TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (`id`))');

        $database = (string) $connection->getDatabaseName();
        $tool = new MasterSchemaInspector;
        $api = new $apiClass('master');

        $definition = $tool->schemaDefinition($connection, $database);
        $this->assertContains('mst_parity_a', array_column($definition, 'name'));
        $this->assertSame($definition, $api->definition($database));
        $this->assertSame($tool->schemaFingerprint($connection, $database), $api->fingerprint($database));
    }
}
