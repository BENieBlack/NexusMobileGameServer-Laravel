<?php

namespace Tests\Feature\Repositories\Master;

use App\Repositories\Master\MstEquipmentLevelRepository;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * MstEquipmentLevelRepository のテスト
 *
 * required_exp は「レベル1から見て、そのレベルに到達するまでの累積経験値」。
 * 境界（ちょうど届く・1足りない・最大レベルを超える）と、
 * 存在しないレアリティ・レベルでの戻り値を固定する。
 *
 * マスターの行は RefreshMultipleDatabases のトランザクションに包まれ、テスト後にロールバックされる。
 * 使うレアリティ（UR・C）の行だけを最初に外して、既存のマスターに左右されないようにする
 */
class MstEquipmentLevelRepositoryTest extends TestCase
{
    use RefreshMultipleDatabases;

    private MstEquipmentLevelRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('master')->table('mst_equipment_level')->whereIn('rarity', ['UR', 'C'])->delete();

        // 並びの検証のため、レベルの昇順では入れない
        $this->insertLevel('UR', 3, 300);
        $this->insertLevel('UR', 1, 0);
        $this->insertLevel('UR', 2, 100);
        $this->insertLevel('C', 2, 50);
        $this->insertLevel('C', 1, 0);
        $this->refreshMstCache();

        $this->repository = app(MstEquipmentLevelRepository::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // ロールバック後に、テスト用の行を載せたキャッシュを捨てる
        $this->refreshMstCache();
    }

    #[Test]
    public function レアリティとレベルで1件引ける(): void
    {
        $found = $this->repository->selectByRarityAndLevel('UR', 2);

        $this->assertNotNull($found);
        $this->assertSame(2, $found->getLevel());
        $this->assertSame(100, $found->getRequiredExp());
        $this->assertSame(50, $this->repository->selectByRarityAndLevel('C', 2)?->getRequiredExp(), '同じレベルでもレアリティで別の行');
    }

    #[Test]
    public function 存在しないレアリティやレベルはnullで返る(): void
    {
        $this->assertNull($this->repository->selectByRarityAndLevel('UR', 4));
        $this->assertNull($this->repository->selectByRarityAndLevel('SSR', 1));
        $this->assertNull($this->repository->findRequiredExpForLevel('UR', 4));
        $this->assertNull($this->repository->findRequiredExpForLevel('SSR', 1));
    }

    #[Test]
    public function レアリティの全レベルをレベル昇順で返す(): void
    {
        $levels = $this->repository->selectAllByRarity('UR');

        $this->assertSame([1, 2, 3], $levels->map(fn ($row) => $row->getLevel())->all());
        $this->assertSame([0, 100, 300], $levels->map(fn ($row) => $row->getRequiredExp())->all());
        $this->assertSame([0, 1, 2], $levels->keys()->all(), '並べ替え後のキーは詰め直される');
        $this->assertCount(0, $this->repository->selectAllByRarity('SSR'));
    }

    #[Test]
    public function 全レベルは全レアリティ分を返す(): void
    {
        $all = $this->repository->selectAll();

        // 他のレアリティの既存行があっても成り立つよう、テーブルの行数と、入れた行の有無で見る
        $this->assertCount(DB::connection('master')->table('mst_equipment_level')->count(), $all);
        $ids = $all->map(fn ($row) => $row->getAttribute('id'))->all();
        foreach (['UR:1', 'UR:2', 'UR:3', 'C:1', 'C:2'] as $id) {
            $this->assertContains($id, $ids);
        }
    }

    #[Test]
    public function 最大レベルはレアリティごとに返り_行が無ければnull(): void
    {
        $this->assertSame(3, $this->repository->selectMaxLevel('UR'));
        $this->assertSame(2, $this->repository->selectMaxLevel('C'));
        $this->assertNull($this->repository->selectMaxLevel('SSR'));
    }

    #[Test]
    public function 累積経験値から現在のレベルを求める(): void
    {
        $this->assertSame(1, $this->repository->calculateLevelFromExp('UR', 0));
        $this->assertSame(1, $this->repository->calculateLevelFromExp('UR', 99), '次のレベルに1足りない');
        $this->assertSame(2, $this->repository->calculateLevelFromExp('UR', 100), 'ちょうど届く');
        $this->assertSame(2, $this->repository->calculateLevelFromExp('UR', 299));
        $this->assertSame(3, $this->repository->calculateLevelFromExp('UR', 300));
        $this->assertSame(3, $this->repository->calculateLevelFromExp('UR', 999999), '最大レベルを超えても最大のまま');
        $this->assertSame(2, $this->repository->calculateLevelFromExp('C', 50), 'レアリティごとの表を見る');
    }

    #[Test]
    public function 経験値が最小に満たないときや行が無いときはレベル1を返す(): void
    {
        // どのレベルにも届かない（0未満）とき、表が無いレアリティのとき
        $this->assertSame(1, $this->repository->calculateLevelFromExp('UR', -1));
        $this->assertSame(1, $this->repository->calculateLevelFromExp('SSR', 500));
    }

    #[Test]
    public function 次のレベルまでの残り経験値を求める(): void
    {
        $this->assertSame(100, $this->repository->calcRemainingExpForNextLevel('UR', 1, 0));
        $this->assertSame(40, $this->repository->calcRemainingExpForNextLevel('UR', 1, 60));
        $this->assertSame(200, $this->repository->calcRemainingExpForNextLevel('UR', 2, 100));
    }

    #[Test]
    public function 残り経験値は負にならず_最大レベルではnullを返す(): void
    {
        // すでに次のレベルの必要経験値を超えている
        $this->assertSame(0, $this->repository->calcRemainingExpForNextLevel('UR', 1, 500));
        $this->assertSame(0, $this->repository->calcRemainingExpForNextLevel('UR', 1, 100), 'ちょうど届いている');
        // 最大レベル（次の行が無い）
        $this->assertNull($this->repository->calcRemainingExpForNextLevel('UR', 3, 300));
        $this->assertNull($this->repository->calcRemainingExpForNextLevel('SSR', 1, 0));
    }

    private function insertLevel(string $rarity, int $level, int $requiredExp): void
    {
        DB::connection('master')->table('mst_equipment_level')->insert([
            'id' => $rarity.':'.$level,
            'rarity' => $rarity,
            'level' => $level,
            'required_exp' => $requiredExp,
        ]);
    }
}
