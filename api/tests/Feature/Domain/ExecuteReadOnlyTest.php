<?php

namespace Tests\Feature\Domain;

use App\Models\Shard\LogLoginBonusReceive;
use App\Models\Shard\TrxItem;
use App\Repositories\Shard\LogLoginBonusReceiveRepository;
use App\Repositories\Shard\TrxItemRepository;
use App\Repositories\Shard\TrxMailboxRepository;
use App\Traits\UseCaseTrait;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use LogicException;
use Nexus\Core\UnitOfWork\Contracts\QueryManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * executeReadOnly()（読み取り専用の入口）の検証
 *
 * トランザクションを張らないこと、書き込みの混入を検知すること、
 * 例外・誤用のあとに状態（キュー）を残さないことを確かめる。
 */
class ExecuteReadOnlyTest extends TestCase
{
    use RefreshMultipleDatabases;

    public function beginDatabaseTransaction(): void
    {
        // テスト自身がトランザクションを張ると BEGIN の有無を確かめられないため、自動ラップしない
    }

    private function useCase(): object
    {
        return new class
        {
            use UseCaseTrait;
        };
    }

    /**
     * キューに INSERT を 1 件積む（flush しないので DB には書かれない）
     */
    private function queueWrite(): void
    {
        $item = new TrxItem(['sys_player_id' => 1, 'mst_item_id' => 'read_only_test_item', 'free_amount' => 1, 'paid_amount' => 0]);
        $item->exists = false;
        app(TrxItemRepository::class)->setModel($item);
    }

    #[Test]
    public function test_returns_callback_result_as_is(): void
    {
        $result = new \stdClass;

        $this->assertSame($result, $this->useCase()->executeReadOnly(fn () => $result));
    }

    #[Test]
    public function test_does_not_begin_or_commit_on_any_connection(): void
    {
        Event::fake([TransactionBeginning::class, TransactionCommitted::class]);

        $levels = $this->useCase()->executeReadOnly(function () {
            $connections = array_merge(['system'], config('database.pitr.active_shard_connections', ['shard1']));

            return array_map(fn (string $conn) => DB::connection($conn)->transactionLevel(), $connections);
        });

        $this->assertSame(array_fill(0, count($levels), 0), $levels);
        Event::assertNotDispatched(TransactionBeginning::class);
        Event::assertNotDispatched(TransactionCommitted::class);
    }

    #[Test]
    public function test_queued_write_throws_outside_production_and_clears_queue(): void
    {
        $queryManager = app(QueryManagerInterface::class);

        try {
            $this->useCase()->executeReadOnly(function () {
                $this->queueWrite();

                return 'done';
            });
            $this->fail('LogicException が投げられるはず');
        } catch (LogicException $e) {
            $this->assertStringContainsString('executeReadOnly', $e->getMessage());
        }

        $this->assertFalse($queryManager->hasPendingWrites());
    }

    #[Test]
    public function test_clean_existing_model_in_queue_is_not_a_write(): void
    {
        // Repository は読み取りのメモリキャッシュにも setModel() を使う。変更の無い既存モデルは書き込みではない
        $result = $this->useCase()->executeReadOnly(function () {
            $item = new TrxItem(['sys_player_id' => 1, 'mst_item_id' => 'read_only_test_item', 'free_amount' => 1, 'paid_amount' => 0]);
            $item->exists = true;
            $item->syncOriginal();
            app(TrxItemRepository::class)->setModel($item);

            return 'done';
        });

        $this->assertSame('done', $result);
    }

    /**
     * callback が書き込みを積んだとき、非本番で LogicException になり、キューが空に戻ることを確かめる
     */
    private function assertWriteIsDetected(callable $queueWrite): void
    {
        try {
            $this->useCase()->executeReadOnly(function () use ($queueWrite) {
                $queueWrite();

                return 'done';
            });
            $this->fail('LogicException が投げられるはず');
        } catch (LogicException $e) {
            $this->assertStringContainsString('executeReadOnly', $e->getMessage());
        }

        $this->assertFalse(app(QueryManagerInterface::class)->hasPendingWrites());
    }

    private function existingItem(): TrxItem
    {
        $item = new TrxItem(['sys_player_id' => 1, 'mst_item_id' => 'read_only_test_item', 'free_amount' => 1, 'paid_amount' => 0]);
        $item->exists = true;
        $item->syncOriginal();

        return $item;
    }

    #[Test]
    public function test_dirty_existing_model_is_detected(): void
    {
        $this->assertWriteIsDetected(function () {
            $item = $this->existingItem();
            $item->setAttribute('free_amount', 99);
            app(TrxItemRepository::class)->setModel($item);
        });
    }

    #[Test]
    public function test_hard_delete_is_detected(): void
    {
        $this->assertWriteIsDetected(fn () => app(TrxItemRepository::class)->hardDeleteModel($this->existingItem()));
    }

    #[Test]
    public function test_soft_delete_is_detected(): void
    {
        // softDeleteModel は is_delete を立てるので、dirty な UPDATE として検知される
        $this->assertWriteIsDetected(fn () => app(TrxItemRepository::class)->softDeleteModel($this->existingItem()));
    }

    #[Test]
    public function test_log_repository_write_is_detected(): void
    {
        // ログは追記のみなので、積まれていれば（新規でなくても）書き込みとみなす
        $this->assertWriteIsDetected(function () {
            $log = new LogLoginBonusReceive(['sys_player_id' => 1]);
            app(LogLoginBonusReceiveRepository::class)->setModel($log);
        });
    }

    #[Test]
    public function test_callback_exception_with_queued_write_logs_warning_and_keeps_original_exception(): void
    {
        $this->app['env'] = 'production';
        Log::spy();

        try {
            $this->useCase()->executeReadOnly(function () {
                $this->queueWrite();

                throw new RuntimeException('boom');
            });
            $this->fail('RuntimeException が伝わるはず');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        Log::shouldHaveReceived('warning')->once()->with(\Mockery::pattern('/executeReadOnly/'), \Mockery::type('array'));
        $this->assertFalse(app(QueryManagerInterface::class)->hasPendingWrites());
    }

    #[Test]
    public function test_queued_write_in_production_logs_error_and_returns_result(): void
    {
        $this->app['env'] = 'production';
        // 他のログ呼び出しが増えても落ちないよう、spy にして error の回数と内容だけ見る
        Log::spy();

        $result = $this->useCase()->executeReadOnly(function () {
            $this->queueWrite();

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertFalse(app(QueryManagerInterface::class)->hasPendingWrites());
        Log::shouldHaveReceived('error')->once()->with(\Mockery::pattern('/executeReadOnly/'));
    }

    #[Test]
    public function test_callback_exception_propagates_and_clears_queue(): void
    {
        try {
            $this->useCase()->executeReadOnly(function () {
                $this->queueWrite();

                throw new RuntimeException('boom');
            });
            $this->fail('RuntimeException が伝わるはず');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertFalse(app(QueryManagerInterface::class)->hasPendingWrites());
    }

    #[Test]
    public function test_lock_read_inside_read_only_still_throws(): void
    {
        // 行ロックはトランザクションが前提。読み取り専用の中で呼ぶと、既存どおり例外になる
        ['player' => $player] = $this->signUpPlayer();
        $this->useSessionPlayer($player->id);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('行ロックはトランザクションの中で呼ぶこと');

        $this->useCase()->executeReadOnly(fn () => app(TrxMailboxRepository::class)->selectByIdForUpdate(1));
    }
}
