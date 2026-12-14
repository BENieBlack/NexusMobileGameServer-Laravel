<?php

namespace Tests\Feature\Repositories\Shard;

use App\Models\Shard\TrxStamina;
use App\Persistence\ApiSession;
use App\Repositories\Shard\TrxStaminaRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use NexusStamina\Constants\StaminaConst;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * TrxStaminaRepository のテスト
 *
 * タイプ別の取得、他プレイヤーを引くときのセッション差し替えと復元、
 * 新規行をキューに積む insertStamina を確かめる。
 *
 * 行は RefreshMultipleDatabases のトランザクションに包まれ、テスト後にロールバックされる。
 * サインアップの初期付与の行は、空のプレイヤーを前提にするため最初に外す。
 */
class TrxStaminaRepositoryTest extends TestCase
{
    use RefreshMultipleDatabases;

    private int $sysPlayerId;

    private int $otherPlayerId;

    protected function setUp(): void
    {
        parent::setUp();

        ['player' => $player] = $this->signUpPlayer();
        ['player' => $other] = $this->signUpPlayer();
        $this->sysPlayerId = $player->id;
        $this->otherPlayerId = $other->id;

        // 基本は2人を同じシャードに置く（別シャードの場合は専用のテストで確かめる）
        $this->assignShard($this->otherPlayerId, 1);
        foreach ([$this->sysPlayerId, $this->otherPlayerId] as $id) {
            DB::connection($this->playerConnection($id))->table('trx_stamina')->where('sys_player_id', $id)->delete();
        }

        // サインアップの初期付与が Repository のキャッシュ（リクエストスコープ）に行を載せているので捨てる
        $this->app->forgetScopedInstances();
        $this->useSessionPlayer($this->sysPlayerId, 1);
    }

    protected function tearDown(): void
    {
        // 別シャードのテストが Redis に載せた接続名を、失敗時も残さない
        Cache::forget("shard:player:{$this->otherPlayerId}");
        ApiSession::clearForTest();

        parent::tearDown();
    }

    #[Test]
    public function タイプを指定して自分のスタミナを引ける(): void
    {
        $this->insertRow($this->sysPlayerId, StaminaConst::TYPE_NORMAL, 40);
        $this->insertRow($this->sysPlayerId, StaminaConst::TYPE_RAID, 3);

        $repository = app(TrxStaminaRepository::class);

        $this->assertSame(40, $repository->selectByType(StaminaConst::TYPE_NORMAL)?->getCurrentStamina());
        $this->assertSame(3, $repository->selectByType(StaminaConst::TYPE_RAID)?->getCurrentStamina());
        $this->assertSame(StaminaConst::TYPE_RAID, $repository->selectByType(StaminaConst::TYPE_RAID)->getType());
    }

    #[Test]
    public function 行の無いタイプはnullで返る(): void
    {
        $this->insertRow($this->sysPlayerId, StaminaConst::TYPE_NORMAL, 40);

        $this->assertNull(app(TrxStaminaRepository::class)->selectByType(StaminaConst::TYPE_PVP));
    }

    #[Test]
    public function 自分の全タイプを返し_他人の行は含めない(): void
    {
        $this->insertRow($this->sysPlayerId, StaminaConst::TYPE_NORMAL, 40);
        $this->insertRow($this->sysPlayerId, StaminaConst::TYPE_RAID, 3);
        $this->insertRow($this->otherPlayerId, StaminaConst::TYPE_PVP, 9);

        $all = app(TrxStaminaRepository::class)->selectAllByPlayer();

        $this->assertCount(2, $all);
        $this->assertEqualsCanonicalizing(
            [StaminaConst::TYPE_NORMAL, StaminaConst::TYPE_RAID],
            $all->map(fn (TrxStamina $row) => $row->getType())->values()->all()
        );
    }

    #[Test]
    public function 他のプレイヤーのスタミナを引いても_セッションは元のプレイヤーに戻る(): void
    {
        $this->insertRow($this->sysPlayerId, StaminaConst::TYPE_NORMAL, 40);
        $this->insertRow($this->otherPlayerId, StaminaConst::TYPE_NORMAL, 7);
        $repository = app(TrxStaminaRepository::class);

        $other = $repository->selectByPlayerAndType($this->otherPlayerId, StaminaConst::TYPE_NORMAL);

        $this->assertSame(7, $other?->getCurrentStamina());
        $this->assertSame($this->sysPlayerId, app(ApiSession::class)->getPlayerId(), 'セッションを元に戻す');
        // 戻した後は自分の行を引く（他人のキャッシュを返さない）
        $this->assertSame(40, $repository->selectByType(StaminaConst::TYPE_NORMAL)?->getCurrentStamina());
    }

    #[Test]
    public function 別のシャードにいる他のプレイヤーの行も引け_終われば自分のシャードに戻る(): void
    {
        $this->insertRow($this->sysPlayerId, StaminaConst::TYPE_NORMAL, 40);
        // 相手をシャード2へ移す（接続名は Redis にも載るので捨てる）
        $this->assignShard($this->otherPlayerId, 2);
        Cache::forget("shard:player:{$this->otherPlayerId}");
        // サインアップの初期付与がシャード2に載っていることがあるので、相手の行だけ外してから入れる
        DB::connection('shard2')->table('trx_stamina')->where('sys_player_id', $this->otherPlayerId)->delete();
        $this->insertRow($this->otherPlayerId, StaminaConst::TYPE_NORMAL, 7);
        $repository = app(TrxStaminaRepository::class);

        $other = $repository->selectByPlayerAndType($this->otherPlayerId, StaminaConst::TYPE_NORMAL);

        $this->assertSame(7, $other?->getCurrentStamina());
        $this->assertSame($this->sysPlayerId, app(ApiSession::class)->getPlayerId());
        $this->assertSame('shard1', app(ApiSession::class)->resolveConnectionNameValue(), '自分のシャードの接続名に戻る');
    }

    #[Test]
    public function 他のプレイヤーに行が無ければnullで返る(): void
    {
        $this->insertRow($this->sysPlayerId, StaminaConst::TYPE_NORMAL, 40);

        $this->assertNull(app(TrxStaminaRepository::class)->selectByPlayerAndType($this->otherPlayerId, StaminaConst::TYPE_NORMAL));
        $this->assertSame($this->sysPlayerId, app(ApiSession::class)->getPlayerId());
    }

    #[Test]
    public function 他のプレイヤーの読み込みで例外が出ても_セッションは元のプレイヤーに戻る(): void
    {
        $this->insertRow($this->sysPlayerId, StaminaConst::TYPE_NORMAL, 40);
        // 差し替えた後の読み込み（selectByType）が失敗する場面を作る
        $repository = new class(app(ApiSession::class)) extends TrxStaminaRepository
        {
            public function selectByType(string $type): ?TrxStamina
            {
                throw new \RuntimeException('読み込みの失敗');
            }
        };

        try {
            $repository->selectByPlayerAndType($this->otherPlayerId, StaminaConst::TYPE_NORMAL);
            $this->fail('例外が外に出るはず');
        } catch (\RuntimeException $e) {
            $this->assertSame('読み込みの失敗', $e->getMessage());
        }

        $this->assertSame($this->sysPlayerId, app(ApiSession::class)->getPlayerId(), '例外でもセッションを元に戻す');
        $this->assertSame('shard1', app(ApiSession::class)->resolveConnectionNameValue(), '自分のシャードの接続名に戻る');
    }

    #[Test]
    public function セッションが未設定のときは差し替えたまま_例外にならず引ける(): void
    {
        $this->insertRow($this->otherPlayerId, StaminaConst::TYPE_NORMAL, 7);
        ApiSession::clearForTest();
        $this->app->forgetScopedInstances();
        $this->assertFalse(app(ApiSession::class)->hasPlayerId());
        $repository = app(TrxStaminaRepository::class);

        $found = $repository->selectByPlayerAndType($this->otherPlayerId, StaminaConst::TYPE_NORMAL);

        $this->assertSame(7, $found?->getCurrentStamina());
        // 元のプレイヤーが無かったので、復元はせず引いた相手のまま
        $this->assertSame($this->otherPlayerId, app(ApiSession::class)->getPlayerId());
    }

    #[Test]
    public function 新規のスタミナ行をキューに積む(): void
    {
        $repository = app(TrxStaminaRepository::class);
        // 読み取りでキャッシュを作ってから、新規行を積む（通常の流れ）
        $this->assertCount(0, $repository->selectAllByPlayer());

        $stamina = $repository->insertStamina(
            $this->sysPlayerId,
            StaminaConst::TYPE_EVENT,
            25,
            1.5,
            '2026-03-15 12:00:00'
        );

        $this->assertFalse($stamina->exists, '新規行として積む');
        $this->assertSame(StaminaConst::TYPE_EVENT, $stamina->getType());
        $this->assertSame(25, $stamina->getCurrentStamina());
        $this->assertSame(1.5, $stamina->getRecoveryRateMultiplier());
        $this->assertSame($stamina, $repository->selectByType(StaminaConst::TYPE_EVENT), '積んだ行をそのまま引ける');

        $this->flushQueue();

        $this->assertDatabaseHas('trx_stamina', [
            'sys_player_id' => $this->sysPlayerId,
            'type' => StaminaConst::TYPE_EVENT,
            'current_stamina' => 25,
            'recovery_rate_multiplier' => 1.5,
        ], $this->playerConnection($this->sysPlayerId));
    }

    private function insertRow(int $sysPlayerId, string $type, int $currentStamina): void
    {
        DB::connection($this->playerConnection($sysPlayerId))->table('trx_stamina')->insert([
            'sys_player_id' => $sysPlayerId,
            'type' => $type,
            'current_stamina' => $currentStamina,
            'last_recovery_at' => '2026-03-15 12:00:00',
        ]);
    }
}
