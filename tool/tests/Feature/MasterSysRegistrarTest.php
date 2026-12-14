<?php

namespace Tests\Feature;

use App\Exceptions\MasterDeployKeyException;
use App\Exceptions\MasterDeployRunException;
use App\Services\MasterDeployService;
use App\Services\MasterSysRegistrar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * MasterSysRegistrar（sys への登録と schedule キャッシュの破棄。db.md 3.6・4.7）のテスト。
 * 登録は MasterDeployService をモックし、COMMIT 不明の読み直しは土台の sys（SQLite）に行を入れて確かめる
 */
class MasterSysRegistrarTest extends MasterVersionedTestCase
{
    private const START_AT = '2026-12-01 00:00:00';

    private MasterDeployService&MockInterface $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = Mockery::mock(MasterDeployService::class);
    }

    private function registrar(): MasterSysRegistrar
    {
        return new MasterSysRegistrar($this->service, $this->invalidator);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(): array
    {
        return ['mst_database' => 'db_x', 'start_at' => self::START_AT];
    }

    private function insertRegistered(): void
    {
        $sys = DB::connection('system');
        $id = $sys->table('sys_deploy_master')->insertGetId([
            'deploy_key' => 2026120101, 'hash' => 'h', 'deploy_date' => '2026-12-01', 'deploy_count' => 1, 'status' => 'x',
            'mst_database' => 'db_x', 'artifact_dir' => 'd', 'schema_fingerprint' => 'f', 'source_kind' => 'build',
        ]);
        $sys->table('sys_deploy')->insert(['deploy_key' => 2026120101, 'start_at' => self::START_AT, 'sys_deploy_master_id' => $id, 'sys_deploy_asset_id' => 0]);
    }

    #[Test]
    public function 登録に成功したらregister_buildの結果にunknown_falseを足して返し_on_unknownは呼ばない(): void
    {
        $registration = ['sys_deploy_master_id' => 1, 'sys_deploy_id' => 2, 'deploy_key' => 3, 'hash' => 'h', 'mst_database' => 'db_x', 'start_at' => self::START_AT, 'is_new' => true, 'warning_list' => []];
        $this->service->shouldReceive('registerBuild')->once()->andReturn($registration);
        $called = false;

        $result = $this->registrar()->register($this->input(), 1, function () use (&$called): void {
            $called = true;
        });

        $this->assertSame([...$registration, 'unknown' => false], $result);
        $this->assertFalse($called);
    }

    #[Test]
    public function commi_t不明でも読み直して登録済みなら成功_警告とunknown_trueを返し_on_unknownを呼ぶ(): void
    {
        $this->service->shouldReceive('registerBuild')->andThrow(MasterDeployKeyException::registerCommitUnknown(new RuntimeException('x')));
        $this->insertRegistered();
        $called = 0;

        $result = $this->registrar()->register($this->input(), 1, function () use (&$called): void {
            $called++;
        });

        $this->assertTrue($result['unknown']);
        $this->assertFalse($result['is_new']);
        $this->assertSame('db_x', $result['mst_database']);
        $this->assertSame(self::START_AT, $result['start_at']);
        $this->assertSame(['register_confirmed_after_error'], array_column($result['warning_list'], 'code'));
        $this->assertSame(1, $called);
    }

    #[Test]
    public function commi_t不明で行が無ければregister_failed_on_unknownは先に呼ばれる(): void
    {
        $this->service->shouldReceive('registerBuild')->andThrow(MasterDeployKeyException::registerCommitUnknown(new RuntimeException('x')));
        $called = 0;

        try {
            $this->registrar()->register($this->input(), 1, function () use (&$called): void {
                $called++;
            });
            $this->fail('例外になるはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::REGISTER_FAILED, $e->errorCode);
        }
        $this->assertSame(1, $called);
    }

    #[Test]
    public function commi_t不明でsysも読めなければregister_unknown(): void
    {
        $this->service->shouldReceive('registerBuild')->andThrow(MasterDeployKeyException::registerCommitUnknown(new RuntimeException('x')));
        Schema::connection('system')->drop('sys_deploy');
        Schema::connection('system')->drop('sys_deploy_master');

        try {
            $this->registrar()->register($this->input());
            $this->fail('例外になるはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::REGISTER_UNKNOWN, $e->errorCode);
            $this->assertSame(500, $e->httpStatus);
        }
    }

    #[Test]
    public function commi_t不明以外の登録の失敗はrun例外に包み直し_on_unknownは呼ばない(): void
    {
        $this->service->shouldReceive('registerBuild')->andThrow(MasterDeployKeyException::registerFailed(new RuntimeException('x')));
        $called = false;

        try {
            $this->registrar()->register($this->input(), null, function () use (&$called): void {
                $called = true;
            });
            $this->fail('例外になるはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::REGISTER_FAILED, $e->errorCode);
            $this->assertSame(500, $e->httpStatus);
        }
        $this->assertFalse($called);
    }

    #[Test]
    public function schedule_キャッシュの破棄に成功したらinvalidated_true(): void
    {
        $this->invalidator->shouldReceive('forgetSchedule')->once()->andReturn(['invalidated' => true, 'failed_key_list' => []]);

        $this->assertSame(['invalidated' => true], $this->registrar()->forgetSchedule());
    }

    #[Test]
    public function schedule_キャッシュの破棄に失敗しても例外にせずinvalidated_false(): void
    {
        $this->invalidator->shouldReceive('forgetSchedule')->once()->andReturn(['invalidated' => false, 'failed_key_list' => ['x']]);
        $this->assertSame(['invalidated' => false], $this->registrar()->forgetSchedule());
    }

    #[Test]
    public function schedule_キャッシュの破棄が例外でも握ってinvalidated_false(): void
    {
        $this->invalidator->shouldReceive('forgetSchedule')->once()->andThrow(new RuntimeException('boom'));

        $this->assertSame(['invalidated' => false], $this->registrar()->forgetSchedule());
    }

    #[Test]
    public function cache警告のcodeはschedule_cache_not_invalidated_だけ(): void
    {
        $warning = $this->registrar()->cacheWarning();

        $this->assertSame('schedule_cache_not_invalidated', $warning['code']);
        $this->assertStringContainsString('clear-cache', $warning['message']);
    }
}
