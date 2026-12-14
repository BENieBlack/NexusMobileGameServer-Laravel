<?php

namespace Tests\Feature;

use App\Exceptions\MasterDeployRunException;
use App\Services\MasterArtifactPlacer;
use App\Services\MasterArtifactStore;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * MasterArtifactPlacer（成果物の配置。db.md 6.5.2）のテスト。置き場（MasterArtifactStore）は差し替える
 */
class MasterArtifactPlacerTest extends TestCase
{
    private const DIR = '2026120101_abcdef0123456789';

    private const HASH = 'abcdef0123456789aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var array<string, array{hash: string, file_name: string, file_size: int, public_url: string}> */
    private array $newTables = [
        'g1' => ['hash' => 'h1', 'file_name' => 'g1_h1.sqlite', 'file_size' => 10, 'public_url' => '/masterdata/'.self::DIR.'/g1_h1.sqlite'],
    ];

    #[Test]
    public function 無ければ置いて_reusedはfalse_渡された表の一覧を返す(): void
    {
        $store = Mockery::mock(MasterArtifactStore::class);
        $store->shouldReceive('manifest')->once()->with(self::DIR)->andReturnNull();
        $store->shouldReceive('put')->once()->with('/work', self::DIR);

        $result = (new MasterArtifactPlacer($store))->place(self::DIR, self::HASH, $this->newTables, '/work');

        $this->assertSame(['reused' => false, 'tables' => $this->newTables], $result);
    }

    #[Test]
    public function 同じhashの完成した成果物があれば置かず_manifestから表の一覧を作る(): void
    {
        $store = Mockery::mock(MasterArtifactStore::class);
        $store->shouldReceive('manifest')->once()->andReturn([
            'hash' => self::HASH,
            'group_list' => [
                ['group' => 'g2', 'file_name' => 'g2_x.sqlite', 'sqlite_sha256' => 'sha2', 'file_size' => '7'],
            ],
        ]);
        $store->shouldNotReceive('put');

        $result = (new MasterArtifactPlacer($store))->place(self::DIR, self::HASH, $this->newTables, '/work');

        $this->assertSame([
            'reused' => true,
            'tables' => ['g2' => ['hash' => 'sha2', 'file_name' => 'g2_x.sqlite', 'file_size' => 7, 'public_url' => '/masterdata/'.self::DIR.'/g2_x.sqlite']],
        ], $result);
    }

    #[Test]
    public function hashが違えばartifact_dir_collision(): void
    {
        $store = Mockery::mock(MasterArtifactStore::class);
        $store->shouldReceive('manifest')->once()->andReturn(['hash' => 'other']);
        $store->shouldNotReceive('put');

        try {
            (new MasterArtifactPlacer($store))->place(self::DIR, self::HASH, $this->newTables, '/work');
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::ARTIFACT_DIR_COLLISION, $e->errorCode);
            $this->assertSame(500, $e->httpStatus);
            $this->assertSame('同じ名前の成果物ディレクトリが既にあり、完全な hash が違います（先頭 16 文字だけが同じ）: '.self::DIR, $e->getMessage());
        }
    }

    #[Test]
    public function 置くのに失敗すればstore_failedで_元の例外を引き継ぐ(): void
    {
        Log::shouldReceive('error')->once()->with('マスターの成果物の配置に失敗', Mockery::type('array'));
        $store = Mockery::mock(MasterArtifactStore::class);
        $store->shouldReceive('manifest')->andReturnNull();
        $failure = new RuntimeException('disk full');
        $store->shouldReceive('put')->andThrow($failure);

        try {
            (new MasterArtifactPlacer($store))->place(self::DIR, self::HASH, $this->newTables, '/work');
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::STORE_FAILED, $e->errorCode);
            $this->assertSame(500, $e->httpStatus);
            $this->assertStringStartsWith('成果物のストレージへの配置に失敗しました: ', $e->getMessage());
            $this->assertSame($failure, $e->getPrevious());
        }
    }

    #[Test]
    public function manifestの読み取りに失敗してもstore_failed(): void
    {
        Log::shouldReceive('error')->once();
        $store = Mockery::mock(MasterArtifactStore::class);
        $store->shouldReceive('manifest')->andThrow(new RuntimeException('unreachable'));
        $store->shouldNotReceive('put');

        try {
            (new MasterArtifactPlacer($store))->place(self::DIR, self::HASH, $this->newTables, '/work');
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::STORE_FAILED, $e->errorCode);
        }
    }

    #[Test]
    public function group_listが無ければ表の一覧は空(): void
    {
        $this->assertSame([], (new MasterArtifactPlacer)->tableMap(['hash' => 'x'], self::DIR));
    }
}
