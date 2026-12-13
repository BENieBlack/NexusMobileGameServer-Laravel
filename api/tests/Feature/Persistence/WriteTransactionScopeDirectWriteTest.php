<?php

namespace Tests\Feature\Persistence;

use App\Domain\DoesNotReturnUpdatedResources;
use App\Domain\TransactionConnections;
use App\Models\Shard\TrxItem;
use App\Persistence\ApiSession;
use App\Persistence\DirectWriteGuard;
use App\Repositories\Shard\TrxItemRepository;
use App\Traits\UseCaseTrait;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use LogicException;
use NexusTidb\Support\TidbMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * QueryManager を通らない直接書き込みの検査（DirectWriteGuard。設計 7.3。2026-12-13 改定で本番・非本番の差を廃止）
 *
 * 観測の方法は WriteTransactionScopeNarrowTest と同じ（外側の DatabaseTransactions が全接続をラップするので
 * transactionLevel() は使えず、TransactionBeginning などのイベントで BEGIN / ROLLBACK した接続を見る）。
 * 直接書き込みには、存在しない sys_player_id への UPDATE（0 行）を使う。SQL は実行され QueryExecuted は出る。
 * 違反は本番・非本番の区別なく常に LogicException にする（Log::error による継続はしない）。
 */
class WriteTransactionScopeDirectWriteTest extends TestCase
{
    use RefreshMultipleDatabases;

    private const VIOLATION_MARK = 'QueryManager を通らない直接書き込み';

    /**
     * @var list<string>
     */
    private array $events = [];

    /**
     * DirectWriteGuard が出すログ（判定の失敗の警告など。違反自体はもう例外になり、ログには出ない）
     *
     * @var list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->events = [];
        $this->logs = [];
        DirectWriteJob::$ran = 0;

        Event::listen(TransactionBeginning::class, function (TransactionBeginning $e): void {
            $this->events[] = 'begin:'.$e->connectionName;
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $e): void {
            $this->events[] = 'commit:'.$e->connectionName;
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $e): void {
            $this->events[] = 'rollback:'.$e->connectionName;
        });
        Log::listen(function ($event): void {
            if (str_contains($event->message, self::VIOLATION_MARK)) {
                $this->logs[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
            }
        });
    }

    protected function tearDown(): void
    {
        TidbMode::resetForTest();

        parent::tearDown();
    }

    private function playerOnShard(int $nodeNo): int
    {
        $sysPlayerId = $this->nonExistentSysPlayerId();
        $this->useSessionPlayer($sysPlayerId, $nodeNo);

        return $sysPlayerId;
    }

    /**
     * @return list<string>
     */
    private function connectionsOf(string $kind): array
    {
        $connections = [];
        foreach ($this->events as $event) {
            if (str_starts_with($event, $kind.':')) {
                $connections[] = substr($event, strlen($kind) + 1);
            }
        }

        return $connections;
    }

    private function makeUseCase(): object
    {
        return new #[DoesNotReturnUpdatedResources('テスト')] class
        {
            use UseCaseTrait;
        };
    }

    private function makeDeclaringUseCase(): object
    {
        return new #[DoesNotReturnUpdatedResources('テスト'), TransactionConnections('shard1')] class
        {
            use UseCaseTrait;
        };
    }

    /**
     * 直接書き込み（UPDATE。0 行）。SQL は実行される
     */
    private function directUpdate(string $connection, int $sysPlayerId): void
    {
        if ($connection === 'system') {
            // system に trx_item は無いので、プレイヤーの表を使う
            DB::connection($connection)->table('sys_player')->where('id', $sysPlayerId)->update(['updated_at' => '2020-01-01 00:00:00']);

            return;
        }

        DB::connection($connection)->table('trx_item')->where('sys_player_id', $sysPlayerId)->update(['free_amount' => 1]);
    }

    // ---- TiDB（絞り込みの対象外） ----

    #[Test]
    public function test_tidb_does_nothing(): void
    {
        // TiDB は絞り込みの対象外のまま（設計 9 節 9）。DirectWriteGuard の枠も積まない
        TidbMode::fakeForTest(true);
        $sysPlayerId = $this->playerOnShard(2);

        $result = $this->makeUseCase()->executeWithTransaction(function () use ($sysPlayerId) {
            $this->directUpdate('shard1', $sysPlayerId);
            $this->assertFalse(app(DirectWriteGuard::class)->isActive());

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame([], $this->logs);
    }

    // ---- 違反（常に例外） ----

    #[Test]
    public function test_throws_logic_exception_and_rolls_back_begun_connections(): void
    {
        $sysPlayerId = $this->playerOnShard(2);

        try {
            $this->makeUseCase()->executeWithTransaction(function () use ($sysPlayerId): void {
                $this->directUpdate('shard1', $sysPlayerId);
            });
            $this->fail('LogicException になるはず');
        } catch (LogicException $e) {
            $this->assertStringContainsString('shard1', $e->getMessage());
            $this->assertStringContainsString('実行済み', $e->getMessage());
        }

        // BEGIN 済みの接続だけ ROLLBACK される（shard1 は BEGIN していない = 書き込みは自動コミット側）
        $this->assertSame(['system', 'shard2'], $this->connectionsOf('begin'));
        $this->assertSame(['system', 'shard2'], $this->connectionsOf('rollback'));
        $this->assertSame([], $this->connectionsOf('commit'));
    }

    #[Test]
    public function test_throws_logic_exception_in_production_too_and_rolls_back_begun_connections(): void
    {
        // 2026-12-13 改定: 本番未リリースのため、本番向けの Log::error のみで継続する分岐は廃止し、
        // 本番・非本番の区別なく常に例外にする（9 節 4・13）
        $this->app->detectEnvironment(fn () => 'production');
        $sysPlayerId = $this->playerOnShard(2);

        try {
            $this->makeUseCase()->executeWithTransaction(function () use ($sysPlayerId): void {
                $this->directUpdate('shard1', $sysPlayerId);
            });
            $this->fail('LogicException になるはず');
        } catch (LogicException $e) {
            $this->assertStringContainsString('shard1', $e->getMessage());
        }

        // 後追い BEGIN はしない（常に例外で止める）
        $this->assertSame(['system', 'shard2'], $this->connectionsOf('begin'));
        $this->assertSame(['system', 'shard2'], $this->connectionsOf('rollback'));
        $this->assertSame([], $this->connectionsOf('commit'));
    }

    // ---- 違反にならない書き込み ----

    #[Test]
    public function test_writes_to_own_shard_system_and_declared_connections_are_not_violations(): void
    {
        $sysPlayerId = $this->playerOnShard(2);

        $this->makeDeclaringUseCase()->executeWithTransaction(function () use ($sysPlayerId): void {
            $this->directUpdate('shard2', $sysPlayerId);
            $this->directUpdate('system', $sysPlayerId); // system は sys_player 等だが、判定は接続名。0 行 UPDATE
            $this->directUpdate('shard1', $sysPlayerId); // 宣言した接続
        });

        $this->assertSame([], $this->logs);
    }

    #[Test]
    public function test_connection_begun_late_by_begin_player_shard_is_not_a_violation(): void
    {
        ApiSession::clearForTest();
        $sysPlayerId = $this->nonExistentSysPlayerId();

        $useCase = new #[DoesNotReturnUpdatedResources('テスト')] class
        {
            use UseCaseTrait;

            public function run(callable $callback): mixed
            {
                return $this->executeWithTransaction(function () use ($callback) {
                    $callback($this);
                });
            }

            public function lateBegin(): void
            {
                $this->beginPlayerShard();
            }
        };

        $useCase->run(function ($self) use ($sysPlayerId): void {
            // sign_up と同じ流れ: 割り当て → プレイヤーを載せる → 自分の shard の BEGIN を足す
            $this->useSessionPlayer($sysPlayerId, 1);
            $self->lateBegin();
            $this->directUpdate('shard1', $sysPlayerId);
        });

        $this->assertSame(['system', 'shard1'], $this->connectionsOf('begin'));
        $this->assertSame([], $this->logs);
    }

    #[Test]
    public function test_outside_write_via_query_manager_is_reported_only_once(): void
    {
        // QueryManager 経由の書き込みは、DML の前に write scope の監査（UseCaseTrait::handleOutsideWrite()）が見る。
        // 直接書き込みの検査（DirectWriteGuard）は isExecutingBatch() の間は数えないので、二重に報告されない
        $sysPlayerId = $this->playerOnShard(2);
        $repository = app(TrxItemRepository::class);

        try {
            $this->makeUseCase()->executeWithTransaction(function () use ($repository, $sysPlayerId): void {
                $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'direct_guard_item', 'free_amount' => 1, 'paid_amount' => 0]);
                $item->exists = false;
                $repository->setConnection('shard1');
                $repository->setModel($item);
            });
            $this->fail('LogicException になるはず');
        } catch (LogicException $e) {
            // QueryManager 経由の監査（UseCaseTrait）の文言であり、DirectWriteGuard の文言ではない
            $this->assertStringContainsString('BEGIN の対象外の接続へ書き込もうとしました', $e->getMessage());
            $this->assertStringNotContainsString(self::VIOLATION_MARK, $e->getMessage());
        }

        // DirectWriteGuard は同じ書き込みを二重に報告しない
        $this->assertSame([], $this->logs);
    }

    // ---- afterCommit の sync ジョブ ----

    #[Test]
    public function test_direct_write_in_after_commit_sync_job_is_excluded(): void
    {
        $sysPlayerId = $this->playerOnShard(2);
        DirectWriteJob::$sysPlayerId = $sysPlayerId;

        $this->makeUseCase()->executeWithTransaction(function (): void {
            DirectWriteJob::dispatch();
        });

        // ジョブは COMMIT のコールバックで走り、BEGIN 外の shard1 へ直接書くが、違反にならない
        $this->assertSame(1, DirectWriteJob::$ran);
        $this->assertSame([], $this->logs);
    }

    // ---- 解除 ----

    #[Test]
    public function test_guard_is_released_after_success_failure_and_nested_calls(): void
    {
        $sysPlayerId = $this->playerOnShard(2);
        $guard = app(DirectWriteGuard::class);

        // 正常終了
        $this->makeUseCase()->executeWithTransaction(fn () => 'ok');
        $this->assertFalse($guard->isActive());

        // 例外（直接書き込みの LogicException を含む）
        try {
            $this->makeUseCase()->executeWithTransaction(function () use ($sysPlayerId): void {
                $this->directUpdate('shard1', $sysPlayerId);
            });
        } catch (LogicException) {
        }
        $this->assertFalse($guard->isActive());

        try {
            $this->makeUseCase()->executeWithTransaction(function (): void {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }
        $this->assertFalse($guard->isActive());

        // 外した後の BEGIN 外の直接書き込みは、検査されない（例外にならない）
        $this->directUpdate('shard1', $sysPlayerId);

        // 入れ子: 内側が終わっても外側は有効。外側の終了で全部外れる
        $outer = $this->makeUseCase();
        $inner = $this->makeUseCase();
        $outer->executeWithTransaction(function () use ($inner, $guard, $sysPlayerId): void {
            $inner->executeWithTransaction(fn () => 'inner');
            $this->assertTrue($guard->isActive());
            $this->expectException(LogicException::class);
            $this->directUpdate('shard1', $sysPlayerId);
        });
    }

    #[Test]
    public function test_guard_is_inactive_after_a_nested_call_ends(): void
    {
        $guard = app(DirectWriteGuard::class);
        $outer = $this->makeUseCase();
        $inner = $this->makeUseCase();

        $outer->executeWithTransaction(function () use ($inner): void {
            $inner->executeWithTransaction(fn () => 'inner');
        });

        $this->assertFalse($guard->isActive());
    }

    #[Test]
    public function test_suspension_is_restored_after_an_exception_inside_suspended(): void
    {
        $sysPlayerId = $this->playerOnShard(2);
        $guard = app(DirectWriteGuard::class);
        $guard->enter('TestUseCase', static fn (): array => ['system', 'shard2']);

        try {
            $guard->suspended(function () use ($sysPlayerId): void {
                // 止めている間は数えない
                $this->directUpdate('shard1', $sysPlayerId);
                throw new \RuntimeException('boom');
            });
            $this->fail('RuntimeException になるはず');
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $this->logs);

        // 例外のあとは、停止が戻って検査が再開される（違反は例外になる）
        try {
            $this->directUpdate('shard1', $sysPlayerId);
            $this->fail('LogicException になるはず');
        } catch (LogicException) {
        }
        $guard->leave();
    }

    #[Test]
    public function test_handle_swallows_a_failure_of_the_judgement_and_logs_a_warning(): void
    {
        $sysPlayerId = $this->playerOnShard(2);
        $warnings = [];
        Log::listen(function ($event) use (&$warnings): void {
            if (str_contains($event->message, '直接書き込みの検査に失敗しました')) {
                $warnings[] = $event->level;
            }
        });
        $guard = app(DirectWriteGuard::class);
        // begun を求める処理が例外を投げる（判定の失敗）
        $guard->enter('TestUseCase', static function (): array {
            throw new \RuntimeException('begun failed');
        });

        try {
            // 判定の失敗は握って業務を止めない
            $this->directUpdate('shard1', $sysPlayerId);
        } finally {
            $guard->leave();
        }

        $this->assertSame(['warning'], $warnings);
        $this->assertSame([], $this->logs);
    }

    #[Test]
    public function test_pretended_writes_are_not_counted(): void
    {
        $sysPlayerId = $this->playerOnShard(2);

        // 非本番なら例外になる書き込みでも、pretend（SQL を実行しない）は数えない
        $this->makeUseCase()->executeWithTransaction(function () use ($sysPlayerId): void {
            DB::connection('shard1')->pretend(function () use ($sysPlayerId): void {
                $this->directUpdate('shard1', $sysPlayerId);
            });
        });

        $this->assertSame([], $this->logs);
    }

    #[Test]
    public function test_frame_does_not_remain_after_an_exception_during_commit(): void
    {
        $this->playerOnShard(2);
        $guard = app(DirectWriteGuard::class);
        Event::listen(TransactionCommitted::class, function (): void {
            throw new \RuntimeException('commit failed');
        });

        try {
            $this->makeUseCase()->executeWithTransaction(fn () => 'ok');
            $this->fail('RuntimeException になるはず');
        } catch (\RuntimeException $e) {
            $this->assertSame('commit failed', $e->getMessage());
        }

        $this->assertFalse($guard->isActive());
    }

    #[Test]
    public function test_listener_is_registered_once_on_the_real_dispatcher_even_under_event_fake(): void
    {
        $sysPlayerId = $this->playerOnShard(2);
        $real = DB::connection('system')->getEventDispatcher();

        // 先に 1 回走らせて、実ディスパッチャへリスナーを登録させる
        $this->makeUseCase()->executeWithTransaction(fn () => 'first');
        $registered = count($real->getListeners(QueryExecuted::class));

        // コンテナの events を差し替える（QueryExecuted は実ディスパッチャへ流れる）
        Event::fake([\stdClass::class]);
        $this->assertNotSame($real, app('events'));

        try {
            $this->makeUseCase()->executeWithTransaction(function () use ($sysPlayerId): void {
                $this->directUpdate('shard1', $sysPlayerId);
            });
            $this->fail('LogicException になるはず');
        } catch (LogicException) {
        }

        // 同じリスナーが増えない。検査は 1 回だけ判定する（例外も 1 回）
        $this->assertSame($registered, count($real->getListeners(QueryExecuted::class)));
    }

    // ---- 無視する SQL ----

    #[Test]
    public function test_select_and_savepoint_are_ignored(): void
    {
        $sysPlayerId = $this->playerOnShard(2);

        $this->makeUseCase()->executeWithTransaction(function () use ($sysPlayerId): void {
            DB::connection('shard1')->table('trx_item')->where('sys_player_id', $sysPlayerId)->get();
            DB::connection('shard1')->select('select 1');
            DB::connection('shard1')->statement('SAVEPOINT direct_guard_test');
            DB::connection('shard1')->statement('RELEASE SAVEPOINT direct_guard_test');
        });

        $this->assertSame([], $this->logs);
    }

    /**
     * @return array<string, array{string, array{kind: string, table: string|null}|null}>
     */
    public static function sqlSamples(): array
    {
        return [
            'insert' => ['insert into `trx_item` (`a`) values (?)', ['kind' => 'insert', 'table' => 'trx_item']],
            'insert ignore' => ['INSERT IGNORE INTO db.trx_item (a) VALUES (1)', ['kind' => 'insert', 'table' => 'trx_item']],
            'replace' => ['replace into `trx_item` (`a`) values (?)', ['kind' => 'insert', 'table' => 'trx_item']],
            'update' => ['update `trx_item` set `a` = ? where `id` = ?', ['kind' => 'update', 'table' => 'trx_item']],
            'delete' => ['delete from `trx_item` where `id` = ?', ['kind' => 'delete', 'table' => 'trx_item']],
            'comment' => ['/* x */ update trx_item set a = 1', ['kind' => 'update', 'table' => 'trx_item']],
            'select' => ['select * from `trx_item`', null],
            'select for update' => ['select * from `trx_item` for update', null],
            'savepoint' => ['SAVEPOINT trans2', null],
            'release' => ['RELEASE SAVEPOINT trans2', null],
            'start' => ['START TRANSACTION', null],
            'commit' => ['COMMIT', null],
            'rollback' => ['ROLLBACK TO SAVEPOINT trans2', null],
        ];
    }

    /**
     * @param  array{kind: string, table: string|null}|null  $expected
     */
    #[Test]
    #[DataProvider('sqlSamples')]
    public function test_parse_write(string $sql, ?array $expected): void
    {
        $this->assertSame($expected, DirectWriteGuard::parseWrite($sql));
    }
}

/**
 * afterCommit で発火し、BEGIN 外の shard1 へ直接書き込むジョブ（キューは sync）
 */
class DirectWriteJob implements ShouldQueue
{
    use Dispatchable;

    public bool $afterCommit = true;

    public static int $ran = 0;

    public static int $sysPlayerId = 0;

    public function handle(): void
    {
        self::$ran++;
        DB::connection('shard1')->table('trx_item')->where('sys_player_id', self::$sysPlayerId)->update(['free_amount' => 1]);
    }
}
