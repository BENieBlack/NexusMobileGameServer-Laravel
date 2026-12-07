<?php

namespace Tests\Feature\Console;

use App\Console\Commands\Master\MigrateVersionsCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Nexus\Core\MasterDeploy\MasterDeployLock;
use Nexus\Core\MasterDeploy\MstSchemaFingerprint;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\RefreshMultipleDatabases;
use Tests\Support\SysDeployFixture;
use Tests\TestCase;

/**
 * mst:migrate-versions（保持している全版の mst DB へマイグレーションを流し、schema_fingerprint を更新する）のテスト
 * 設計: docs/design/master-distribution/db.md 4.8、api.md 10 節・11.1（A11）
 *
 * 版は 3 つの MySQL の DB で作る。基底 DB（nexus-testing-master。対象外であることを確かめる）、
 * 2 つ目の mst DB（migrations 表あり）、使い捨ての DB（基底 DB の表定義の複製で migrations 表なし。tool の版の DB と同じ作り）。
 * 流すマイグレーションは一時ディレクトリの「表を 1 つ足す」ファイル（--path と --realpath で渡す）。
 * DDL はトランザクションで戻らないので、テストの終わりに足した表・記録・使い捨ての DB を消す。
 */
class MigrateVersionsCommandTest extends TestCase
{
    use RefreshMultipleDatabases;

    private const PROBE_TABLE = 'mst_migrate_probe';

    private string $baseDatabase = '';

    private string $altDatabase = '';

    private string $scratchDatabase = '';

    private string $pathDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDatabase = (string) config('database.connections.master.database');
        $this->altDatabase = $this->ensureAltMstMigrated();
        $this->scratchDatabase = config('app.name').'-testing-master-9999999999-migratescratch';

        $this->cleanProbe();
        $this->createScratchDatabase();

        $this->pathDir = sys_get_temp_dir().'/mst-migrate-versions-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->pathDir);
        File::put($this->pathDir.'/2099_01_01_000001_create_mst_migrate_probe.php', <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::connection('master')->create('mst_migrate_probe', function (Blueprint $table) {
                        $table->string('id')->primary();
                    });
                }

                public function down(): void
                {
                    Schema::connection('master')->dropIfExists('mst_migrate_probe');
                }
            };
            PHP);

        SysDeployFixture::clear();
    }

    protected function tearDown(): void
    {
        $this->cleanProbe();
        DB::connection('master_alt')->statement('DROP DATABASE IF EXISTS `'.$this->scratchDatabase.'`');
        File::deleteDirectory($this->pathDir);
        DB::purge('master_alt');

        parent::tearDown();
    }

    #[Test]
    public function dry_runは対象の版と現在の指紋を出すだけで何も流さず更新しない(): void
    {
        SysDeployFixture::insert(2026010101, null, true, $this->altDatabase);
        SysDeployFixture::insert(2026010201, null, true, $this->scratchDatabase);
        SysDeployFixture::insert(2026010301, null, true, 'nexus-testing-master-dropped', true);
        DB::connection('system')->table('sys_deploy_master')->where('mst_database', $this->altDatabase)->update(['schema_fingerprint' => str_repeat('a', 64)]);
        DB::connection('system')->table('sys_deploy_master')->where('mst_database', $this->scratchDatabase)->update(['schema_fingerprint' => str_repeat('b', 64)]);
        $before = $this->fingerprintMap();

        $output = new BufferedOutput;
        $exitCode = Artisan::call('mst:migrate-versions', ['--dry-run' => true, '--path' => [$this->pathDir], '--realpath' => true], $output);
        $text = $output->fetch();

        $this->assertSame(0, $exitCode);
        $this->assertMatchesRegularExpression('/'.preg_quote($this->altDatabase, '/').' +\| '.str_repeat('a', 64).'/', $text);
        $this->assertMatchesRegularExpression('/'.preg_quote($this->scratchDatabase, '/').' +\| '.str_repeat('b', 64).'/', $text);
        $this->assertStringNotContainsString('nexus-testing-master-dropped', $text);

        $this->assertFalse($this->hasProbe($this->altDatabase));
        $this->assertFalse($this->hasProbe($this->scratchDatabase));
        $this->assertSame($before, $this->fingerprintMap());
    }

    #[Test]
    public function 保持している全版にマイグレーションを流して指紋を更新し_基底_d_bは対象外で_接続を元に戻す(): void
    {
        SysDeployFixture::insert(2026010101, null, true, $this->altDatabase);
        SysDeployFixture::insert(2026010201, null, true, $this->scratchDatabase);
        SysDeployFixture::insert(2026010301, null, true, 'nexus-testing-master-dropped', true);
        $droppedBefore = $this->fingerprintMap()['nexus-testing-master-dropped'];

        $this->artisan('mst:migrate-versions', ['--path' => [$this->pathDir], '--realpath' => true])->assertExitCode(0);

        $this->assertTrue($this->hasProbe($this->altDatabase));
        $this->assertTrue($this->hasProbe($this->scratchDatabase));
        $this->assertFalse($this->hasProbe($this->baseDatabase), '基底 DB は対象外');

        $map = $this->fingerprintMap();
        foreach ([$this->altDatabase, $this->scratchDatabase] as $database) {
            $this->assertSame((new MstSchemaFingerprint)->fingerprint($database), $map[$database]);
            $this->assertNotSame(hash('sha256', 'schema_test'), $map[$database]);
        }
        $this->assertSame($droppedBefore, $map['nexus-testing-master-dropped'], '掃除済みの版は触らない');

        $this->assertSame($this->baseDatabase, config('database.connections.master.database'));
        $this->assertSame($this->baseDatabase, DB::connection('master')->getDatabaseName());
        $this->assertLockFree();
    }

    #[Test]
    public function 一つの版で失敗しても最後まで流し_失敗した版の指紋は更新せず終了コード1になる(): void
    {
        // deploy_key の小さい順に流すので、失敗する版（DB が無い）を先頭にする
        SysDeployFixture::insert(2026010101, null, true, 'nexus-testing-master-missing-db');
        SysDeployFixture::insert(2026010201, null, true, $this->scratchDatabase);
        $before = $this->fingerprintMap();

        $this->artisan('mst:migrate-versions', ['--path' => [$this->pathDir], '--realpath' => true])
            ->expectsOutputToContain('失敗した版: 1 / 2')
            ->expectsOutputToContain('nexus-testing-master-missing-db')
            ->assertExitCode(1);

        $this->assertTrue($this->hasProbe($this->scratchDatabase), '失敗した版の後ろの版も流す');
        $map = $this->fingerprintMap();
        $this->assertSame($before['nexus-testing-master-missing-db'], $map['nexus-testing-master-missing-db']);
        $this->assertNotSame($before[$this->scratchDatabase], $map[$this->scratchDatabase]);
        $this->assertSame($this->baseDatabase, config('database.connections.master.database'));
        $this->assertLockFree();
    }

    #[Test]
    public function ロックが取れないときは待たずに失敗し_何も流さない(): void
    {
        SysDeployFixture::insert(2026010101, null, true, $this->scratchDatabase);
        $before = $this->fingerprintMap();

        config(['database.connections.system_other' => config('database.connections.system')]);
        $holder = DB::connection('system_other');
        $name = (new MasterDeployLock)->name();
        $this->assertSame(1, (int) $holder->selectOne('SELECT GET_LOCK(?, 0) AS l', [$name])->l);

        try {
            $this->artisan('mst:migrate-versions', ['--path' => [$this->pathDir], '--realpath' => true])
                ->expectsOutputToContain('実行中')
                ->assertExitCode(1);
        } finally {
            $holder->selectOne('SELECT RELEASE_LOCK(?) AS l', [$name]);
            DB::purge('system_other');
        }

        $this->assertFalse($this->hasProbe($this->scratchDatabase));
        $this->assertSame($before, $this->fingerprintMap());
    }

    #[Test]
    public function ロック名は_nexus_master_deploy_にsysのd_b名を付け_64文字を超えたらmd5で縮める(): void
    {
        $lock = new MasterDeployLock;
        $this->assertSame('nexus_master_deploy:'.config('database.connections.system.database'), $lock->name());

        $long = str_repeat('x', 60);
        config(['database.connections.system_long' => [...config('database.connections.system'), 'database' => $long]]);
        $name = 'nexus_master_deploy:'.md5('nexus_master_deploy:'.$long);
        $this->assertSame($name, $this->nameOn('system_long'));
    }

    #[Test]
    public function 指紋は_mst表の構造だけで決まり_表の追加で変わる(): void
    {
        // master 接続はテストのトランザクションの中で information_schema が古いままなので、別の接続で読む
        $fingerprint = new MstSchemaFingerprint('master_alt');
        $first = $fingerprint->fingerprint($this->scratchDatabase);

        $this->assertSame($first, $fingerprint->fingerprint($this->scratchDatabase));
        $this->assertSame(hash('sha256', json_encode($fingerprint->definition($this->scratchDatabase), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $first);

        DB::connection('master_alt')->statement('CREATE TABLE `'.$this->scratchDatabase.'`.`'.self::PROBE_TABLE.'` (id VARCHAR(255) NOT NULL PRIMARY KEY)');
        $this->assertNotSame($first, $fingerprint->fingerprint($this->scratchDatabase));

        // mst_ で始まらない表（migrations など）は指紋に入らない
        DB::connection('master_alt')->statement('DROP TABLE `'.$this->scratchDatabase.'`.`'.self::PROBE_TABLE.'`');
        DB::connection('master_alt')->statement('CREATE TABLE `'.$this->scratchDatabase.'`.`other_table` (id INT)');
        $this->assertSame($first, $fingerprint->fingerprint($this->scratchDatabase));
    }

    #[Test]
    public function dry_runはロックを取らない(): void
    {
        SysDeployFixture::insert(2026010101, null, true, $this->scratchDatabase);

        config(['database.connections.system_other' => config('database.connections.system')]);
        $holder = DB::connection('system_other');
        $name = (new MasterDeployLock)->name();
        $holder->selectOne('SELECT GET_LOCK(?, 0) AS l', [$name]);

        try {
            $this->artisan('mst:migrate-versions', ['--dry-run' => true])->assertExitCode(0);
        } finally {
            $holder->selectOne('SELECT RELEASE_LOCK(?) AS l', [$name]);
            DB::purge('system_other');
        }
    }

    #[Test]
    public function mst_databaseが基底_d_bの名前の版は流さず失敗にする(): void
    {
        SysDeployFixture::insert(2026010101, null, true, $this->baseDatabase);
        SysDeployFixture::insert(2026010201, null, true, $this->scratchDatabase);

        $this->artisan('mst:migrate-versions', ['--path' => [$this->pathDir], '--realpath' => true])
            ->expectsOutputToContain('失敗した版: 1 / 2')
            ->assertExitCode(1);

        $this->assertFalse($this->hasProbe($this->baseDatabase));
        $this->assertTrue($this->hasProbe($this->scratchDatabase));
    }

    #[Test]
    public function migrations表がある版はそれを信じて流し_本物のマイグレーション全部が適用済みなら何も流れず指紋は基底と一致する(): void
    {
        // tool の版の作成と同じ: mst_% の表定義に加えて migrations 表の定義と行を基底から写す（createScratchDatabase が表定義を写す）
        $this->copyMigrationsToScratch();
        SysDeployFixture::insert(2026010101, null, true, $this->scratchDatabase);
        $count = DB::connection('master_alt')->table($this->scratchDatabase.'.migrations')->count();

        $this->artisan('mst:migrate-versions')->expectsOutputToContain('Nothing to migrate')->assertExitCode(0);

        $this->assertSame($count, DB::connection('master_alt')->table($this->scratchDatabase.'.migrations')->count());
        $fingerprint = new MstSchemaFingerprint('master_alt');
        $this->assertSame($fingerprint->fingerprint($this->baseDatabase), $this->fingerprintMap()[$this->scratchDatabase]);
    }

    #[Test]
    public function migrations表が無い旧版は_指紋が違うとき基底の最新のbatchだけが流れる(): void
    {
        // 基底の記録に batch 2（今回のリリースの追加分）を足す。旧版は batch 1 の状態で、指紋は基底と違う
        DB::connection('master')->table('migrations')->insert(['migration' => '2099_01_01_000001_create_mst_migrate_probe', 'batch' => 2]);
        $this->makeScratchDiffer();
        SysDeployFixture::insert(2026010101, null, true, $this->scratchDatabase);

        $this->artisan('mst:migrate-versions', ['--path' => [$this->pathDir], '--realpath' => true])->assertExitCode(0);

        $this->assertTrue($this->hasProbe($this->scratchDatabase), 'batch 2 だけが流れる');
        $batches = DB::connection('master_alt')->table($this->scratchDatabase.'.migrations')->pluck('batch', 'migration')->all();
        $this->assertSame(2, $batches['2099_01_01_000001_create_mst_migrate_probe']);
        $this->assertSame([1, 2], array_values(array_unique(array_values($batches))));
    }

    #[Test]
    public function migrations表が無く指紋が違うのに基底のbatchが1つだけの旧版は推測せず失敗にする(): void
    {
        $this->makeScratchDiffer();
        SysDeployFixture::insert(2026010101, null, true, $this->scratchDatabase);

        $this->artisan('mst:migrate-versions', ['--path' => [$this->pathDir], '--realpath' => true])
            ->expectsOutputToContain('batch が 1 つだけ')
            ->assertExitCode(1);

        $this->assertFalse($this->hasProbe($this->scratchDatabase));
        $this->assertFalse($this->hasMigrationsTable($this->scratchDatabase));
        $this->assertSame(hash('sha256', 'schema_test'), $this->fingerprintMap()[$this->scratchDatabase]);
    }

    #[Test]
    public function migrations表が空の旧版は失敗にする(): void
    {
        DB::connection('master_alt')->statement('CREATE TABLE `'.$this->scratchDatabase.'`.`migrations` LIKE `'.$this->baseDatabase.'`.`migrations`');
        SysDeployFixture::insert(2026010101, null, true, $this->scratchDatabase);

        $this->artisan('mst:migrate-versions', ['--path' => [$this->pathDir], '--realpath' => true])
            ->expectsOutputToContain('migrations 表が空')
            ->assertExitCode(1);

        $this->assertFalse($this->hasProbe($this->scratchDatabase));
        $this->assertSame(hash('sha256', 'schema_test'), $this->fingerprintMap()[$this->scratchDatabase]);
    }

    #[Test]
    public function 初期化の写しの途中で失敗したら作りかけのmigrations表を残さない(): void
    {
        $command = app(MigrateVersionsCommand::class);
        $method = new ReflectionMethod($command, 'prepareMigrationsTable');

        config(['database.connections.master.database' => $this->scratchDatabase]);
        DB::purge('master');
        try {
            $fingerprint = (new MstSchemaFingerprint('master_alt'))->fingerprint($this->scratchDatabase);
            // migration 列（255 文字）に入らない値で、写しの INSERT を失敗させる
            $method->invoke($command, $this->scratchDatabase, $fingerprint, [['migration' => str_repeat('x', 300), 'batch' => 1]]);
            $this->fail('例外になるはず');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(AssertionFailedError::class, $e);
        } finally {
            config(['database.connections.master.database' => $this->baseDatabase]);
            DB::purge('master');
        }

        $this->assertFalse($this->hasMigrationsTable($this->scratchDatabase), '作りかけの表は DROP する');
    }

    private function copyMigrationsToScratch(): void
    {
        $connection = DB::connection('master_alt');
        $connection->statement('CREATE TABLE `'.$this->scratchDatabase.'`.`migrations` LIKE `'.$this->baseDatabase.'`.`migrations`');
        $connection->statement('INSERT INTO `'.$this->scratchDatabase.'`.`migrations` SELECT * FROM `'.$this->baseDatabase.'`.`migrations`');
    }

    /**
     * 使い捨ての DB の指紋を基底 DB と違うものにする（mst_ の表を 1 つ足す）
     */
    private function makeScratchDiffer(): void
    {
        DB::connection('master_alt')->statement('CREATE TABLE `'.$this->scratchDatabase.'`.`mst_scratch_extra` (id VARCHAR(64) NOT NULL PRIMARY KEY)');
    }

    private function hasMigrationsTable(string $database): bool
    {
        return DB::connection('master_alt')->selectOne(
            "SELECT 1 AS found FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'migrations'",
            [$database],
        ) !== null;
    }

    private function nameOn(string $connection): string
    {
        // name() は system 接続を使うので、一時的に system を差し替えて読む
        $original = config('database.connections.system');
        config(['database.connections.system' => config("database.connections.{$connection}")]);
        DB::purge('system');
        try {
            return (new MasterDeployLock)->name();
        } finally {
            config(['database.connections.system' => $original]);
            DB::purge('system');
        }
    }

    private function assertLockFree(): void
    {
        $row = DB::connection('master_alt')->selectOne('SELECT IS_FREE_LOCK(?) AS f', [(new MasterDeployLock)->name()]);
        $this->assertSame(1, (int) $row->f, '終わったらロックを外す');
    }

    /**
     * @return array<string, string> mst_database => schema_fingerprint
     */
    private function fingerprintMap(): array
    {
        return DB::connection('system')->table('sys_deploy_master')->pluck('schema_fingerprint', 'mst_database')->all();
    }

    private function hasProbe(string $database): bool
    {
        return DB::connection('master_alt')->selectOne(
            'SELECT 1 AS found FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$database, self::PROBE_TABLE],
        ) !== null;
    }

    private function cleanProbe(): void
    {
        $connection = DB::connection('master_alt');
        $connection->statement('DROP TABLE IF EXISTS `'.$this->altDatabase.'`.`'.self::PROBE_TABLE.'`');
        $connection->statement('DROP TABLE IF EXISTS `'.$this->baseDatabase.'`.`'.self::PROBE_TABLE.'`');
        $connection->statement('DROP DATABASE IF EXISTS `'.$this->scratchDatabase.'`');
        if ($connection->getSchemaBuilder()->hasTable('migrations')) {
            $connection->table('migrations')->where('migration', 'like', '%create_mst_migrate_probe')->delete();
        }
    }

    private function createScratchDatabase(): void
    {
        $connection = DB::connection('master_alt');
        $connection->statement('CREATE DATABASE `'.$this->scratchDatabase.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $tables = $connection->select("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE 'mst\\_%'", [$this->baseDatabase]);
        foreach ($tables as $row) {
            $connection->statement('CREATE TABLE `'.$this->scratchDatabase.'`.`'.$row->t.'` LIKE `'.$this->baseDatabase.'`.`'.$row->t.'`');
        }
    }
}
