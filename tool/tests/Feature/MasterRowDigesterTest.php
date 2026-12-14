<?php

namespace Tests\Feature;

use App\Exceptions\MasterDeployRunException;
use App\Services\GoogleSpreadsheetService;
use App\Services\MasterArtifactStore;
use App\Services\MasterBuildRunner;
use App\Services\MasterRowDigester;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * MasterRowDigester（追従検出の row_digest の計算。db.md 6.7 の R28）のテスト。実物の MySQL で作業用 DB を作って捨てる
 */
class MasterRowDigesterTest extends MasterVersionedTestCase
{
    #[Test]
    public function build時のmanifestのrow_digest_listと一致し_作業用_d_bを残さない(): void
    {
        $a = $this->buildVersion(2026112201);
        $manifest = json_decode((string) Storage::disk(MasterArtifactStore::DISK)->get($a['artifact_dir'].'/manifest.json'), true);

        $digest = (new MasterRowDigester(sheetServiceFactory: $this->lastSheetFactory()))->compute(2026112201);

        $this->assertSame($manifest['row_digest_list'], $digest);
        $this->assertSame([$a['mst_database']], $this->databaseList());
    }

    #[Test]
    public function master_build_runnerのcompute_row_digestと同じ結果を返す(): void
    {
        $this->buildVersion(2026112201);
        $sheets = $this->lastSheetFactory();

        $this->assertSame(
            (new MasterBuildRunner(sheetServiceFactory: $sheets))->computeRowDigest(2026112201),
            (new MasterRowDigester(sheetServiceFactory: $sheets))->compute(2026112201),
        );
    }

    #[Test]
    public function シートの内容が変われば_digestも変わる(): void
    {
        $this->buildVersion(2026112201);
        $before = (new MasterRowDigester(sheetServiceFactory: $this->lastSheetFactory()))->compute(2026112201);

        $this->buildVersion(2026112202, 'b');
        $after = (new MasterRowDigester(sheetServiceFactory: $this->lastSheetFactory()))->compute(2026112202);

        $this->assertNotSame($before, $after);
    }

    #[Test]
    public function 認証情報が無ければsheet_not_configuredで作業用_d_bを作らない(): void
    {
        $factory = function () {
            $service = Mockery::mock(GoogleSpreadsheetService::class);
            $service->shouldReceive('isConfigured')->andReturn(false);

            return $service;
        };

        $this->expectCode(MasterDeployRunException::SHEET_NOT_CONFIGURED, $factory);
    }

    #[Test]
    public function シートを読めなければsheet_read_failedで作業用_d_bを作らない(): void
    {
        $factory = function () {
            $service = Mockery::mock(GoogleSpreadsheetService::class);
            $service->shouldReceive('isConfigured')->andReturn(true);
            $service->shouldReceive('readAllMasterTabs')->andThrow(new RuntimeException('google down'));

            return $service;
        };

        $this->expectCode(MasterDeployRunException::SHEET_READ_FAILED, $factory);
    }

    #[Test]
    public function 検証に失敗すればsheet_invalidで作業用_d_bを作らない(): void
    {
        $sheets = $this->assembled([
            'mst_item' => [$this->entry('mst_item', 'x', '123456789', ['name' => 'X', 'price' => '1', 'rarity' => 'C'])],
        ]);
        $factory = function () use ($sheets) {
            $service = Mockery::mock(GoogleSpreadsheetService::class);
            $service->shouldReceive('isConfigured')->andReturn(true);
            $service->shouldReceive('readAllMasterTabs')->andReturn($sheets);

            return $service;
        };

        $this->expectCode(MasterDeployRunException::SHEET_INVALID, $factory);
    }

    private function expectCode(string $code, \Closure $factory): void
    {
        try {
            (new MasterRowDigester(sheetServiceFactory: $factory))->compute(2026112201);
            $this->fail('例外が投げられなかった');
        } catch (MasterDeployRunException $e) {
            $this->assertSame($code, $e->errorCode);
        }
        $this->assertSame([], $this->databaseList());
    }
}
