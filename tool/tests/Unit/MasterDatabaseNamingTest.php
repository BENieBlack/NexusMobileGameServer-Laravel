<?php

namespace Tests\Unit;

use App\Exceptions\MasterDeployRunException;
use App\Services\MasterDatabaseNaming;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MasterDatabaseNaming の入出力の固定（DB を使わない）
 *
 * 設計: docs/design/master-distribution/db.md 4.1・4.2・4.6
 */
class MasterDatabaseNamingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Config::set('app.name', 'nexus');
        Config::set('app.env', 'qa');
        Config::set('database.connections.master.database', 'nexus-qa-master');
    }

    #[Test]
    public function 設定から名前と接頭辞を組み立てる(): void
    {
        $naming = new MasterDatabaseNaming;

        $this->assertSame('nexus', $naming->appName());
        $this->assertSame('qa', $naming->env());
        $this->assertSame('nexus-qa-master', $naming->expectedBaseDatabase());
        $this->assertSame('nexus-qa-master', $naming->baseDatabase());
        $this->assertSame('nexus-qa-master-', $naming->prefix());
    }

    #[Test]
    public function 設定を変えると次の呼び出しに反映される(): void
    {
        $naming = new MasterDatabaseNaming;
        Config::set('app.env', 'local');
        Config::set('database.connections.master.database', 'other');

        $this->assertSame('nexus-local-master-', $naming->prefix());
        $this->assertSame('other', $naming->baseDatabase());
    }

    #[Test]
    public function 版の_d_b名はhashの先頭16文字だけを使う(): void
    {
        $naming = new MasterDatabaseNaming;

        $this->assertSame('nexus-qa-master-7-abcdefghijklmnop', $naming->versionName(7, 'abcdefghijklmnopqrstuvwxyz'));
        $this->assertSame('nexus-qa-master-7-abc', $naming->versionName(7, 'abc'));
    }

    #[Test]
    public function 作業用_d_b名の時刻はu_t_cの秒で_時刻を渡さなければ現在時刻を使う(): void
    {
        $naming = new MasterDatabaseNaming;

        $this->assertMatchesRegularExpression(
            '/^nexus-qa-master-work-20261130180405-[a-z0-9]{4}$/D',
            $naming->workName(Carbon::parse('2026-12-01 03:04:05.999', 'Asia/Tokyo')),
        );

        Carbon::setTestNow(Carbon::parse('2026-01-02 03:04:05', 'UTC'));
        try {
            $this->assertMatchesRegularExpression('/^nexus-qa-master-work-20260102030405-[a-z0-9]{4}$/D', $naming->workName());
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function 自環境の名前かの判定(): void
    {
        $naming = new MasterDatabaseNaming;

        $this->assertTrue($naming->isOwnName('nexus-qa-master-2026120101-0f3c1a2b3c4d5e6f'));
        $this->assertTrue($naming->isOwnName('nexus-qa-master-work-20261201000000-ab12'));
        foreach (['nexus-qa-master', 'nexus-qa-master-', 'nexus-local-master-1-a', 'nexus-qa-master-a b', 'nexus-qa-master-a`b', "nexus-qa-master-a\n"] as $name) {
            $this->assertFalse($naming->isOwnName($name), $name);
        }
    }

    #[Test]
    public function 基底_d_bと接続の_d_bが違えば_isownnameは基底側も除く(): void
    {
        Config::set('database.connections.master.database', 'nexus-qa-master-9');

        $this->assertFalse((new MasterDatabaseNaming)->isOwnName('nexus-qa-master-9'));
    }

    #[Test]
    public function 設定が正しければ例外を投げない(): void
    {
        (new MasterDatabaseNaming)->assertConfiguration();

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function app_nameとenvの長さの合計が上限を超えると例外(): void
    {
        Config::set('app.name', str_repeat('a', 26));
        Config::set('app.env', 'abc');

        try {
            (new MasterDatabaseNaming)->assertConfiguration();
            $this->fail('例外が投げられるはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::MST_DATABASE_NAME_TOO_LONG, $e->errorCode);
            $this->assertSame(500, $e->httpStatus);
            $this->assertStringContainsString('28 文字を超えています', $e->getMessage());
            $this->assertStringEndsWith(': 29', $e->getMessage());
        }
    }

    #[Test]
    public function 合計が上限ちょうどなら通る(): void
    {
        Config::set('app.name', str_repeat('a', 25));
        Config::set('app.env', 'abc');
        Config::set('database.connections.master.database', str_repeat('a', 25).'-abc-master');

        (new MasterDatabaseNaming)->assertConfiguration();

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function 基底_d_bの名前が合わなければ例外(): void
    {
        Config::set('database.connections.master.database', 'nexus-prod-master');

        try {
            (new MasterDatabaseNaming)->assertConfiguration();
            $this->fail('例外が投げられるはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::BASE_DATABASE_MISMATCH, $e->errorCode);
            $this->assertSame(500, $e->httpStatus);
            $this->assertStringContainsString('（nexus-prod-master）', $e->getMessage());
            $this->assertStringContainsString('（nexus-qa-master）と一致しません', $e->getMessage());
        }
    }

    #[Test]
    public function quoteはバッククォートで囲み中のバッククォートを二重にする(): void
    {
        $this->assertSame('`mst_item`', MasterDatabaseNaming::quote('mst_item'));
        $this->assertSame('`a``b`', MasterDatabaseNaming::quote('a`b'));
        $this->assertSame('````', MasterDatabaseNaming::quote('`'));
        $this->assertSame('``', MasterDatabaseNaming::quote(''));
        $this->assertSame('`nexus-qa-master`', MasterDatabaseNaming::quote('nexus-qa-master'));
    }
}
