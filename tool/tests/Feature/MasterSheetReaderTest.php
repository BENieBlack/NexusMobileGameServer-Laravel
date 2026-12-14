<?php

namespace Tests\Feature;

use App\Exceptions\MasterDeployRunException;
use App\Services\GoogleSpreadsheetService;
use App\Services\MasterArtifactStore;
use App\Services\MasterBuildRunner;
use App\Services\MasterDeployKeyPolicy;
use App\Services\MasterImportService;
use App\Services\MasterRowDigester;
use App\Services\MasterSheetReader;
use App\Services\MasterSheetValidator;
use Closure;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * MasterSheetReader（build と追従検出が共有する、シート・マスター定義の読み込み・検証・畳み）のテスト。基底 DB は実物の MySQL
 */
class MasterSheetReaderTest extends MasterVersionedTestCase
{
    #[Test]
    public function 基底_d_bから表ごとの列とrarity列の型を読む(): void
    {
        $schema = $this->reader($this->factory($this->assembled([])))->loadMstSchema();

        $this->assertSame(['id', 'name', 'price', 'rarity', 'deploy_key', 'created_at', 'updated_at'], $schema['columns']['mst_item']);
        $this->assertSame(['id', 'name', 'created_at', 'updated_at'], $schema['columns']['mst_vip_login_bonus']);
        $this->assertSame(['mst_empty', 'mst_item', 'mst_item__l10n', 'mst_vip_login_bonus'], array_keys($schema['columns']));
        $this->assertSame(['mst_item'], array_keys($schema['rarity']));
        $this->assertSame('enum', $schema['rarity']['mst_item']['rarity']['kind']);
    }

    #[Test]
    public function 注入したファクトリのシートを読む(): void
    {
        $sheets = $this->assembled([]);

        $this->assertSame($sheets, $this->reader($this->factory($sheets))->readSheets(['mst_item' => ['id']]));
    }

    #[Test]
    public function 認証情報が無ければsheet_not_configured(): void
    {
        $factory = function () {
            $service = Mockery::mock(GoogleSpreadsheetService::class);
            $service->shouldReceive('isConfigured')->andReturn(false);

            return $service;
        };

        $this->assertCode(MasterDeployRunException::SHEET_NOT_CONFIGURED, 422, fn () => $this->reader($factory)->readSheets([]));
    }

    #[Test]
    public function ファクトリが例外を投げてもsheet_not_configured(): void
    {
        $factory = static function (): GoogleSpreadsheetService {
            throw new RuntimeException('no credentials');
        };

        $this->assertCode(MasterDeployRunException::SHEET_NOT_CONFIGURED, 422, fn () => $this->reader($factory)->readSheets([]));
    }

    #[Test]
    public function 読めなければsheet_read_failed(): void
    {
        $factory = function () {
            $service = Mockery::mock(GoogleSpreadsheetService::class);
            $service->shouldReceive('isConfigured')->andReturn(true);
            $service->shouldReceive('readAllMasterTabs')->andThrow(new RuntimeException('google down'));

            return $service;
        };

        $this->assertCode(MasterDeployRunException::SHEET_READ_FAILED, 502, fn () => $this->reader($factory)->readSheets([]));
    }

    #[Test]
    public function prepareは_read_validate_foldの順にコールバックを呼び_畳んだ結果を返す(): void
    {
        $sheets = $this->assembled([
            'mst_item' => [$this->entry('mst_item', 'a', '2026010101', ['name' => 'A', 'price' => '1', 'rarity' => 'C'])],
        ]);
        $phases = [];

        $prepared = $this->reader($this->factory($sheets))->prepare(2026112201, false, function (string $phase) use (&$phases): void {
            $phases[] = $phase;
        });

        $this->assertSame(['read', 'validate', 'fold'], $phases);
        $this->assertNull($prepared['inventory']);
        $this->assertSame(0, $prepared['validation']['error_total']);
        $this->assertSame(['a'], array_map(static fn (array $e): string => (string) $e['id'], $prepared['folded']['mst_item']['adopted']));
    }

    #[Test]
    public function 検証に失敗すればsheet_invalidでfoldの段階には進まない(): void
    {
        $sheets = $this->assembled([
            'mst_item' => [$this->entry('mst_item', 'x', '123456789', ['name' => 'X', 'price' => '1', 'rarity' => 'C'])],
        ]);
        $phases = [];

        $this->assertCode(MasterDeployRunException::SHEET_INVALID, 422, function () use ($sheets, &$phases): void {
            $this->reader($this->factory($sheets))->prepare(2026112201, false, function (string $phase) use (&$phases): void {
                $phases[] = $phase;
            });
        });
        $this->assertSame(['read', 'validate'], $phases);
    }

    #[Test]
    public function dry_runでは棚卸しを返す(): void
    {
        $sheets = $this->assembled([
            'mst_item' => [$this->entry('mst_item', 'a', '2026010101', ['name' => 'A', 'price' => '1', 'rarity' => 'C'])],
        ]);

        $prepared = $this->reader($this->factory($sheets))->prepare(2026112201, true);

        $this->assertIsArray($prepared['inventory']);
    }

    #[Test]
    public function deploy_keyの引き当ては_l10n表を除き_採用行のidと元のdeploy_keyを返す(): void
    {
        $folded = [
            'mst_item' => ['adopted' => [['id' => 'a', 'deploy_key' => '2026010101'], ['id' => 'b']]],
            'mst_item__l10n' => ['adopted' => [['id' => 'a', 'deploy_key' => '2026010101']]],
        ];

        $this->assertSame(
            ['mst_item' => ['a' => '2026010101', 'b' => '']],
            $this->reader($this->factory($this->assembled([])))->buildDeployKeyLookup($folded),
        );
    }

    #[Test]
    public function load_failedは原因を包んでload_failedにする(): void
    {
        $e = $this->reader($this->factory($this->assembled([])))->loadFailed(new RuntimeException('boom'));

        $this->assertSame(MasterDeployRunException::LOAD_FAILED, $e->errorCode);
        $this->assertSame(500, $e->httpStatus);
        $this->assertStringStartsWith('DB への投入に失敗しました: ', $e->getMessage());
    }

    #[Test]
    public function 基底_d_bにdeploy_key列を持たない表を含むシートでも_buildのmanifestと追従検出のdigestが一致する(): void
    {
        $sheets = $this->assembled([
            'mst_item' => [
                $this->entry('mst_item', 'a', '2026010101', ['name' => 'A', 'price' => '100', 'rarity' => 'C']),
                $this->entry('mst_item', 'b', '2026112201', ['name' => 'B', 'price' => '']),
            ],
            'mst_item__l10n' => [
                $this->entry('mst_item__l10n', 'a', '2026010101', ['name' => 'エー'], 'ja'),
            ],
            'mst_vip_login_bonus' => [
                $this->entry('mst_vip_login_bonus', 'v1', '2026010101', ['name' => 'V']),
            ],
        ]);
        $factory = $this->factory($sheets);

        $deploy = (new MasterBuildRunner(lock: $this->lock, sheetServiceFactory: $factory, invalidator: $this->invalidator))->run()['deploy'];
        $manifest = json_decode((string) Storage::disk(MasterArtifactStore::DISK)->get($deploy['artifact_dir'].'/manifest.json'), true);

        $this->assertNotSame([], $manifest['row_digest_list']);
        $this->assertSame($manifest['row_digest_list'], (new MasterRowDigester(sheetServiceFactory: $factory))->compute(2026112201));
        $this->assertSame($manifest['row_digest_list'], (new MasterBuildRunner(sheetServiceFactory: $factory))->computeRowDigest(2026112201));
    }

    private function reader(Closure $factory): MasterSheetReader
    {
        return new MasterSheetReader(new MasterSheetValidator(MasterDeployKeyPolicy::fromConfig()), new MasterImportService, $factory);
    }

    /**
     * @param  array<string, mixed>  $sheets
     */
    private function factory(array $sheets): Closure
    {
        return function () use ($sheets) {
            $service = Mockery::mock(GoogleSpreadsheetService::class);
            $service->shouldReceive('isConfigured')->andReturn(true);
            $service->shouldReceive('readAllMasterTabs')->andReturn($sheets);

            return $service;
        };
    }

    private function assertCode(string $code, int $status, Closure $call): void
    {
        try {
            $call();
            $this->fail('例外が投げられなかった');
        } catch (MasterDeployRunException $e) {
            $this->assertSame($code, $e->errorCode);
            $this->assertSame($status, $e->httpStatus);
        }
    }
}
