<?php

namespace Tests\Unit;

use App\Exceptions\MasterDeployRunException;
use App\Services\MasterVersionDatabase;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MasterVersionDatabase の DROP・CREATE の名前の保護（DB を使わない部分）。
 * 命名は MasterDatabaseNamingTest、作成・投入・スキーマ版は MasterBuildRunnerTest が実物の MySQL で確かめる。
 *
 * 設計: docs/design/master-distribution/db.md 4.1・4.2・4.6
 */
class MasterVersionDatabaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Config::set('app.name', 'nexus');
        Config::set('app.env', 'qa');
        Config::set('database.connections.master.database', 'nexus-qa-master');
    }

    #[Test]
    public function dro_pは自環境の接頭辞が付いた名前だけで_基底_d_bと他の環境と接頭辞だけの名前は拒否する(): void
    {
        $databases = new MasterVersionDatabase;
        $databases->assertOwnName('nexus-qa-master-2026120101-0f3c1a2b3c4d5e6f');
        $databases->assertOwnName('nexus-qa-master-work-20261201000000-ab12');

        foreach ([
            'nexus-qa-master',                              // 基底 DB
            'nexus-qa-master-',                             // 接頭辞だけ
            'nexus-local-master-2026120101-0f3c1a2b3c4d5e6f', // 他の環境
            'nexus-testing-tool-master',
            'nexus-qa-system',
            'mysql',
            'nexus-qa-master-x`; DROP DATABASE y; --',      // 不正な文字
        ] as $name) {
            try {
                $databases->drop($name);
                $this->fail("{$name} は拒否されるはず");
            } catch (MasterDeployRunException $e) {
                $this->assertSame(MasterDeployRunException::DROP_FORBIDDEN, $e->errorCode, $name);
                $this->assertSame(403, $e->httpStatus);
            }
        }
    }

    #[Test]
    public function 作成も同じ名前の保護を通る(): void
    {
        $this->expectException(MasterDeployRunException::class);

        (new MasterVersionDatabase)->createFromBase('nexus-qa-master');
    }
}
