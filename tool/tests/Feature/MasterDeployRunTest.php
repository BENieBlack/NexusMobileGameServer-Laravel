<?php

namespace Tests\Feature;

use App\Services\MasterDeployRun;
use App\Services\MasterRunRecord;
use App\Services\MasterVersionDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * MasterDeployRun（1 回の実行の状態と DROP）のテスト。tool 接続は SQLite のメモリに差し替え、MasterVersionDatabase は Mockery で差し替える
 */
class MasterDeployRunTest extends TestCase
{
    private MasterRunRecord $record;

    /** @var MasterVersionDatabase&MockInterface */
    private $databases;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('database.connections.tool', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::purge('tool');
        Schema::connection('tool')->create('tol_master_deploy_run', function ($t) {
            $t->id();
            $t->string('kind');
            $t->string('status');
            $t->string('phase');
            $t->string('mst_database')->nullable();
            $t->string('app_env', 32);
            $t->text('summary')->nullable();
            $t->dateTime('started_at');
            $t->dateTime('updated_at')->nullable();
        });
        Carbon::setTestNow('2026-11-23 12:00:00');
        $this->record = new MasterRunRecord;
        $this->databases = Mockery::mock(MasterVersionDatabase::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('tool');
        parent::tearDown();
    }

    private function newRun(bool $withRecord = true): MasterDeployRun
    {
        $id = null;
        if ($withRecord) {
            $id = DB::connection('tool')->table('tol_master_deploy_run')->insertGetId([
                'kind' => 'import', 'status' => 'running', 'phase' => 'start', 'app_env' => 'testing', 'started_at' => '2026-11-23 12:00:00',
            ]);
        }

        return new MasterDeployRun($id, $this->record, $this->databases);
    }

    /** @return array<string, mixed> */
    private function row(MasterDeployRun $run): array
    {
        return (array) DB::connection('tool')->table('tol_master_deploy_run')->where('id', $run->id)->first();
    }

    /** @return array<string, mixed> */
    private function decoded(MasterDeployRun $run): array
    {
        return json_decode($run->encodeSummary(), true);
    }

    #[Test]
    public function phaseとrecordは実行記録を更新する(): void
    {
        $run = $this->newRun();
        $run->phase('version_db');
        $this->assertSame('version_db', $this->row($run)['phase']);
        $run->record(['status' => 'succeeded']);
        $this->assertSame('succeeded', $this->row($run)['status']);
    }

    #[Test]
    public function idがnullならrecordとphaseは何もしない(): void
    {
        $run = $this->newRun(false);
        $this->assertNull($run->id);
        $run->phase('x');
        $run->record(['status' => 'x']);
        $this->assertSame(0, DB::connection('tool')->table('tol_master_deploy_run')->count());
    }

    #[Test]
    public function putはsummaryに書き符号化にcreatedが入る(): void
    {
        $run = $this->newRun();
        $run->put('loaded', 3);
        $this->assertSame(['loaded' => 3], $run->summary());
        $this->assertSame(['loaded' => 3, 'created_database_list' => []], $this->decoded($run));
    }

    #[Test]
    public function record_createdは一覧に足し実行記録のsummaryを更新する(): void
    {
        $run = $this->newRun();
        $run->recordCreated('mst_a');
        $this->assertTrue($run->isCreated('mst_a'));
        $this->assertFalse($run->isCreated('mst_b'));
        $this->assertSame(['created_database_list' => ['mst_a']], json_decode($this->row($run)['summary'], true));
        $this->assertArrayNotHasKey('work_database', $run->summary());
    }

    #[Test]
    public function record_createdのworkはsummaryにwork_databaseを書く(): void
    {
        $run = $this->newRun();
        $run->recordCreated('work_a', true);
        $this->assertSame('work_a', $run->summary()['work_database']);
        $this->assertSame('work_a', json_decode($this->row($run)['summary'], true)['work_database']);
    }

    #[Test]
    public function begin_createはmst_databaseを書いて一覧に足す(): void
    {
        $run = $this->newRun();
        $run->beginCreate('mst_a');
        $this->assertSame('mst_a', $this->row($run)['mst_database']);
        $this->assertTrue($run->isCreated('mst_a'));
    }

    #[Test]
    public function forget_createdは_dro_pせず一覧から外す(): void
    {
        $this->databases->shouldNotReceive('drop');
        $run = $this->newRun();
        $run->recordCreated('mst_a');
        $run->forgetCreated('mst_a');
        $this->assertFalse($run->isCreated('mst_a'));
    }

    #[Test]
    public function drop_createdは捨てて一覧から外す(): void
    {
        $this->databases->shouldReceive('drop')->once()->with('mst_a');
        $run = $this->newRun();
        $run->recordCreated('mst_a');
        $run->dropCreated('mst_a');
        $this->assertFalse($run->isCreated('mst_a'));
    }

    #[Test]
    public function drop_createdは失敗を握って一覧に残す(): void
    {
        Log::spy();
        $this->databases->shouldReceive('drop')->once()->with('mst_a')->andThrow(new RuntimeException('boom'));
        $run = $this->newRun();
        $run->recordCreated('mst_a');
        $run->dropCreated('mst_a');
        $this->assertTrue($run->isCreated('mst_a'));
        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function drop_for_failureは通常は全部捨てる(): void
    {
        $this->databases->shouldReceive('drop')->once()->with('mst_a');
        $this->databases->shouldReceive('drop')->once()->with('work_a');
        $run = $this->newRun();
        $run->recordCreated('work_a', true);
        $run->recordCreated('mst_a');
        $run->dropForFailure();
        $this->assertFalse($run->isCreated('work_a'));
        $this->assertFalse($run->isCreated('mst_a'));
    }

    #[Test]
    public function keep_databases後のdrop_for_failureは作業用_d_b以外を残す(): void
    {
        $this->databases->shouldReceive('drop')->once()->with('work_a');
        $run = $this->newRun();
        $run->recordCreated('work_a', true);
        $run->recordCreated('mst_a');
        $run->keepDatabases();
        $run->dropForFailure();
        $this->assertFalse($run->isCreated('work_a'));
        $this->assertTrue($run->isCreated('mst_a'));
    }

    #[Test]
    public function drop_all_createdはkeep_databasesでも全部捨てる(): void
    {
        $this->databases->shouldReceive('drop')->once()->with('work_a');
        $this->databases->shouldReceive('drop')->once()->with('mst_a');
        $run = $this->newRun();
        $run->recordCreated('work_a', true);
        $run->recordCreated('mst_a');
        $run->keepDatabases();
        $run->dropAllCreated();
        $this->assertFalse($run->isCreated('mst_a'));
        $this->assertFalse($run->isCreated('work_a'));
    }

    #[Test]
    public function absorb_failure_extraは決まったキーだけsummaryへ写す(): void
    {
        $run = $this->newRun();
        $run->absorbFailureExtra(['error_total' => 2, 'error_count_by_code' => ['a' => 2], 'other' => 1]);
        $this->assertSame(['error_total' => 2, 'error_count_by_code' => ['a' => 2]], $run->summary());
    }

    #[Test]
    public function new_temp_dirは作ってcleanup_temp_dirsで消す(): void
    {
        $run = $this->newRun(false);
        $dir = $run->newTempDir();
        $this->assertDirectoryExists($dir);
        $run->cleanupTempDirs();
        $this->assertDirectoryDoesNotExist($dir);
    }
}
