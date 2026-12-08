<?php

namespace Tests\Feature\Persistence;

use App\Domain\DoesNotReturnUpdatedResources;
use App\Domain\TransactionConnections;
use App\Models\Shard\TrxItem;
use App\Models\System\SysPlayer;
use App\Persistence\ApiSession;
use App\Repositories\Shard\TrxItemRepository;
use App\Repositories\System\SysPlayerRepository;
use App\Traits\UseCaseTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nexus\Core\UnitOfWork\Contracts\QueryManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * 書き込みトランザクションの絞り込みの `detect`（設計 7.1 の PR 1）
 *
 * `detect` は BEGIN / COMMIT を変えず（全 shard のまま）、flush のときに
 * 「絞っていたら対象（system ＋ 自分の shard ＋ 宣言）の外になる書き込み」を Log::warning に記録するだけ。
 * `all`（既定）は何もしない。
 *
 * テストは外側の DatabaseTransactions が全接続をラップするので、BEGIN の対象そのものは見えない。
 * ここで確かめるのは、警告が出る・出ないと、処理が成功すること。
 * 絞った場合の自分の shard 以外へ出る書き込みには、PITR ログの shard1 固定（設計 5 節）を使う
 * （shard2 のプレイヤーの trx 書き込みでは、PITR ログだけが shard1 へ出る）。
 */
class WriteTransactionScopeDetectTest extends TestCase
{
    use RefreshMultipleDatabases;

    private const WARNING_PREFIX = 'write_transaction_scope(detect)';

    private function setScope(string $scope): void
    {
        config(['database.pitr.transaction_scope' => $scope]);
    }

    /**
     * プレイヤーを nodeNo のシャードに割り当て、セッションに載せる
     */
    private function playerOnShard(int $nodeNo): int
    {
        $sysPlayerId = $this->nonExistentSysPlayerId();
        $this->useSessionPlayer($sysPlayerId, $nodeNo);

        return $sysPlayerId;
    }

    /**
     * 自分の shard へ trx を 1 行書く UseCase（宣言なし）を実行する
     */
    private function writeOwnShardTrx(int $sysPlayerId): mixed
    {
        $useCase = new #[DoesNotReturnUpdatedResources('テスト')] class
        {
            use UseCaseTrait;
        };

        return $this->runTrxWrite($useCase, $sysPlayerId);
    }

    private function runTrxWrite(object $useCase, int $sysPlayerId): mixed
    {
        $repository = app(TrxItemRepository::class);

        return $useCase->executeWithTransaction(function () use ($repository, $sysPlayerId) {
            $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'scope_test_item', 'free_amount' => 1, 'paid_amount' => 0]);
            $item->exists = false;
            $repository->setModel($item);

            return 'done';
        });
    }

    /**
     * detect の警告を集める（Log::listen。警告以外のログは無視する）
     *
     * @var list<array{message: string, context: array<string, mixed>}>
     */
    private array $detectWarnings = [];

    private function captureWarnings(): void
    {
        $this->detectWarnings = [];
        Log::listen(function ($event): void {
            if ($event->level === 'warning' && str_starts_with($event->message, self::WARNING_PREFIX)) {
                $this->detectWarnings[] = ['message' => $event->message, 'context' => $event->context];
            }
        });
    }

    private function assertNoDetectWarning(): void
    {
        $this->assertSame([], $this->detectWarnings);
    }

    #[Test]
    public function test_all_does_not_warn_and_behaves_as_before(): void
    {
        $this->setScope('all');
        $this->captureWarnings();
        $sysPlayerId = $this->playerOnShard(2);

        $this->assertSame('done', $this->runTrxWrite($this->makeUseCase(), $sysPlayerId));

        $this->assertNoDetectWarning();
        $this->assertSame(1, DB::connection('shard2')->table('trx_item')->where('sys_player_id', $sysPlayerId)->count());
    }

    #[Test]
    public function test_invalid_value_is_treated_as_all(): void
    {
        $this->setScope('unknown');
        $this->captureWarnings();
        $sysPlayerId = $this->playerOnShard(2);

        $this->assertSame('done', $this->runTrxWrite($this->makeUseCase(), $sysPlayerId));

        $this->assertNoDetectWarning();
    }

    #[Test]
    public function test_detect_warns_about_write_outside_the_narrowed_scope_and_still_succeeds(): void
    {
        $this->setScope('detect');
        $this->captureWarnings();
        // shard2 のプレイヤー: trx は shard2（対象内）、PITR ログは shard1 固定（絞ると対象外）
        $sysPlayerId = $this->playerOnShard(2);

        $this->assertSame('done', $this->runTrxWrite($this->makeUseCase(), $sysPlayerId));

        // 処理は成功し、書き込みも従来どおり入る
        $this->assertSame(1, DB::connection('shard2')->table('trx_item')->where('sys_player_id', $sysPlayerId)->count());

        $this->assertCount(1, $this->detectWarnings);
        $context = $this->detectWarnings[0]['context'];
        $this->assertSame(['system', 'shard2'], $context['allowed_connections']);
        $this->assertSame(['shard1' => ['pitr_log:log_change_trx']], $context['outside_writes']);
        $this->assertIsString($context['use_case']);
    }

    #[Test]
    public function test_detect_does_not_warn_for_declared_connection(): void
    {
        $this->setScope('detect');
        $this->captureWarnings();
        $sysPlayerId = $this->playerOnShard(2);

        $useCase = new #[DoesNotReturnUpdatedResources('テスト'), TransactionConnections('shard1')] class
        {
            use UseCaseTrait;
        };

        $this->assertSame('done', $this->runTrxWrite($useCase, $sysPlayerId));

        $this->assertNoDetectWarning();
    }

    #[Test]
    public function test_detect_does_not_warn_when_writing_only_own_shard(): void
    {
        $this->setScope('detect');
        $this->captureWarnings();
        // shard1 のプレイヤー: trx も PITR ログも shard1（自分の shard）
        $sysPlayerId = $this->playerOnShard(1);

        $this->assertSame('done', $this->writeOwnShardTrx($sysPlayerId));

        $this->assertNoDetectWarning();
    }

    #[Test]
    public function test_detect_does_not_warn_when_writing_only_system(): void
    {
        $this->setScope('detect');
        $this->captureWarnings();
        $sysPlayerId = $this->playerOnShard(2);
        $player = SysPlayer::create(['uuid' => 'scope-test-'.$sysPlayerId, 'my_id' => 'SC'.$sysPlayerId, 'name' => 'a', 'level' => 1, 'level_exp' => 0]);
        $repository = app(SysPlayerRepository::class);

        $result = $this->makeUseCase()->executeWithTransaction(function () use ($repository, $player) {
            $player->name = 'b';
            $repository->setModel($player);

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertNoDetectWarning();
        $this->assertSame('b', DB::connection('system')->table('sys_player')->where('id', $player->id)->value('name'));
    }

    #[Test]
    public function test_detect_works_without_player_in_session_and_targets_system_only(): void
    {
        $this->setScope('detect');
        $this->captureWarnings();
        // 認証前・コンソール相当: ApiSession にプレイヤーが居ない
        ApiSession::clearForTest();
        $this->assertFalse(ApiSession::hasSysPlayerId());
        $player = SysPlayer::create(['uuid' => 'scope-test-nosession', 'my_id' => 'SCNS', 'name' => 'a', 'level' => 1, 'level_exp' => 0]);
        $repository = app(SysPlayerRepository::class);

        $result = $this->makeUseCase()->executeWithTransaction(function () use ($repository, $player) {
            $player->name = 'b';
            $repository->setModel($player);

            return 'done';
        });

        // 例外にならず、system のみへの書き込みは警告されない
        $this->assertSame('done', $result);
        $this->assertNoDetectWarning();
    }

    #[Test]
    public function test_audit_is_cleared_after_the_use_case(): void
    {
        $this->setScope('detect');
        $this->captureWarnings();
        $sysPlayerId = $this->playerOnShard(2);
        $this->runTrxWrite($this->makeUseCase(), $sysPlayerId);

        // 次の（監査しない）処理で、前の監査設定が残って警告しない
        $this->setScope('all');
        $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'scope_test_item2', 'free_amount' => 1, 'paid_amount' => 0]);
        $item->exists = false;
        app(TrxItemRepository::class)->setModel($item);
        app(QueryManagerInterface::class)->flush();

        // 前の detect の警告 1 件だけで、監査を止めた後の flush では増えない
        $this->assertCount(1, $this->detectWarnings);
    }

    #[Test]
    public function test_detect_does_not_stop_the_use_case_when_the_audit_itself_fails(): void
    {
        $this->setScope('detect');
        $sysPlayerId = $this->playerOnShard(2);
        // 警告の書き込みが必ず失敗する状況（突き合わせ後の記録が壊れる）を作る
        Log::listen(function ($event): void {
            if (str_starts_with($event->message, self::WARNING_PREFIX)) {
                throw new \RuntimeException('audit broken');
            }
        });

        $this->assertSame('done', $this->runTrxWrite($this->makeUseCase(), $sysPlayerId));
        $this->assertSame(1, DB::connection('shard2')->table('trx_item')->where('sys_player_id', $sysPlayerId)->count());
    }

    #[Test]
    public function test_audit_is_cleared_when_the_callback_throws(): void
    {
        $this->setScope('detect');
        $this->captureWarnings();
        $sysPlayerId = $this->playerOnShard(2);

        try {
            $this->makeUseCase()->executeWithTransaction(function (): void {
                throw new \RuntimeException('boom');
            });
            $this->fail('例外が伝わるはず');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        // ロールバック後に監査が残っていれば、次の flush（shard2 の PITR ログ）で警告が出てしまう
        $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'scope_test_item3', 'free_amount' => 1, 'paid_amount' => 0]);
        $item->exists = false;
        app(TrxItemRepository::class)->setModel($item);
        app(QueryManagerInterface::class)->flush();

        $this->assertNoDetectWarning();
    }

    private function makeUseCase(): object
    {
        return new #[DoesNotReturnUpdatedResources('テスト')] class
        {
            use UseCaseTrait;
        };
    }
}
