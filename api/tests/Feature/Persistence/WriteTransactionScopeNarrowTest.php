<?php

namespace Tests\Feature\Persistence;

use App\Domain\DoesNotReturnUpdatedResources;
use App\Domain\Player\Contracts\InitialGrantInterface;
use App\Domain\TransactionConnections;
use App\Models\Shard\TrxItem;
use App\Persistence\ApiSession;
use App\Repositories\Shard\TrxItemRepository;
use App\Traits\UseCaseTrait;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use LogicException;
use Nexus\Core\UnitOfWork\Contracts\QueryManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * 書き込みトランザクションの絞り込みの `narrow`（設計 7.1 の PR 3）
 *
 * 観測の方法: テストは外側の DatabaseTransactions が全接続をラップしているので、`transactionLevel()` の絶対値や
 * 「START TRANSACTION が出たか」は見えない（BEGIN は SAVEPOINT になり、DB::listen にも出ない）。
 * そのため Laravel の TransactionBeginning / TransactionCommitted / TransactionRolledBack の
 * イベント（入れ子でも発火する）を記録し、「どの接続で BEGIN / COMMIT / ROLLBACK したか」と順序を見る。
 * 見えないもの: 実 DB 側で START TRANSACTION か SAVEPOINT か、接続確立（物理接続）の有無。
 */
class WriteTransactionScopeNarrowTest extends TestCase
{
    use RefreshMultipleDatabases;

    /**
     * commit のイベントとジョブの発火を、同じ時系列に記録する（recordJobFiringAmongCommits）
     *
     * @var list<string>
     */
    private array $firingTimeline = [];

    /**
     * トランザクションのイベント（'begin:system' のような文字列。発火順）
     *
     * @var list<string>
     */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        ScopeNarrowRecordingJob::$fired = [];
        $this->events = [];

        // 外側の DatabaseTransactions の BEGIN より後に登録するので、テストの中の BEGIN だけを記録する
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $e): void {
            $this->events[] = 'begin:'.$e->connectionName;
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $e): void {
            $this->events[] = 'commit:'.$e->connectionName;
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $e): void {
            $this->events[] = 'rollback:'.$e->connectionName;
        });
    }

    private function setScope(string $scope): void
    {
        config(['database.pitr.transaction_scope' => $scope]);
    }

    private function playerOnShard(int $nodeNo): int
    {
        $sysPlayerId = $this->nonExistentSysPlayerId();
        $this->useSessionPlayer($sysPlayerId, $nodeNo);

        return $sysPlayerId;
    }

    /**
     * @return list<string> 指定した種類（begin / commit / rollback）のイベントの接続名（順序どおり）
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
     * trx_item を 1 行書く（modelConnection が null なら自分の shard。指定すると行も PITR ログもその接続へ出る）
     */
    private function writeTrx(object $useCase, int $sysPlayerId, ?string $modelConnection = null, bool $thenFail = false): mixed
    {
        $repository = app(TrxItemRepository::class);

        return $useCase->executeWithTransaction(function () use ($repository, $sysPlayerId, $modelConnection, $thenFail) {
            $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'narrow_test_item', 'free_amount' => 1, 'paid_amount' => 0]);
            $item->exists = false;
            if ($modelConnection !== null) {
                $repository->setConnection($modelConnection);
            }
            $repository->setModel($item);

            if ($thenFail) {
                // flush の前に失敗する（キューは flush されず、DML は出ない）
                throw new \RuntimeException('boom');
            }

            return 'done';
        });
    }

    private function countTrx(string $connection, int $sysPlayerId): int
    {
        return DB::connection($connection)->table('trx_item')->where('sys_player_id', $sysPlayerId)->count();
    }

    // ---- BEGIN の集合 ----

    #[Test]
    public function test_narrow_begins_only_system_and_own_shard_and_commits_in_the_same_order(): void
    {
        $this->setScope('narrow');
        $sysPlayerId = $this->playerOnShard(2);

        $this->assertSame('done', $this->writeTrx($this->makeUseCase(), $sysPlayerId));

        // shard1 には BEGIN も COMMIT も出ない。重複（同名の 2 回目 = SAVEPOINT）も無い
        $this->assertSame(['system', 'shard2'], $this->connectionsOf('begin'));
        $this->assertSame(['system', 'shard2'], $this->connectionsOf('commit'));
        $this->assertSame([], $this->connectionsOf('rollback'));
        $this->assertSame(1, $this->countTrx('shard2', $sysPlayerId));
    }

    #[Test]
    public function test_narrow_uses_shard1_for_a_shard1_player(): void
    {
        $this->setScope('narrow');
        $sysPlayerId = $this->playerOnShard(1);

        $this->writeTrx($this->makeUseCase(), $sysPlayerId);

        $this->assertSame(['system', 'shard1'], $this->connectionsOf('begin'));
        $this->assertSame(1, $this->countTrx('shard1', $sysPlayerId));
    }

    #[Test]
    #[DataProvider('unnarrowedScopes')]
    public function test_all_and_detect_still_begin_every_shard(string $scope): void
    {
        $this->setScope($scope);
        $sysPlayerId = $this->playerOnShard(2);

        $this->writeTrx($this->makeUseCase(), $sysPlayerId);

        // 従来どおり: system + shard1 + shard1（log 用の同名）+ shard2 + shard2
        $this->assertSame(['system', 'shard1', 'shard1', 'shard2', 'shard2'], $this->connectionsOf('begin'));
        $this->assertSame(['system', 'shard1', 'shard1', 'shard2', 'shard2'], $this->connectionsOf('commit'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unnarrowedScopes(): array
    {
        return ['all' => ['all'], 'detect' => ['detect']];
    }

    #[Test]
    public function test_narrow_adds_declared_connections_after_own_shard_without_duplicates(): void
    {
        $this->setScope('narrow');
        $sysPlayerId = $this->playerOnShard(2);

        // 宣言した shard1 は 4.5 規則 (1) の位置（自分の shard の後）。宣言した接続への書き込みは例外にならない
        $this->assertSame('done', $this->writeTrx($this->makeDeclaringUseCase(), $sysPlayerId, 'shard1'));

        $this->assertSame(['system', 'shard2', 'shard1'], $this->connectionsOf('begin'));
        $this->assertSame(['system', 'shard2', 'shard1'], $this->connectionsOf('commit'));
        $this->assertSame(1, $this->countTrx('shard1', $sysPlayerId));
    }

    #[Test]
    public function test_narrow_without_player_begins_system_only(): void
    {
        $this->setScope('narrow');
        ApiSession::clearForTest();

        $this->assertSame('x', $this->makeUseCase()->executeWithTransaction(fn () => 'x'));

        // 認証前・コンソール相当: 自分の shard を引こうとして例外にならない
        $this->assertSame(['system'], $this->connectionsOf('begin'));
        $this->assertSame(['system'], $this->connectionsOf('commit'));
    }

    #[Test]
    public function test_narrow_rolls_back_exactly_the_begun_connections(): void
    {
        $this->setScope('narrow');
        $sysPlayerId = $this->playerOnShard(2);

        try {
            $this->writeTrx($this->makeUseCase(), $sysPlayerId, null, true);
            $this->fail('例外が伝わるはず');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(['system', 'shard2'], $this->connectionsOf('rollback'));
        $this->assertSame([], $this->connectionsOf('commit'));
    }

    // ---- 宣言外の書き込み ----

    #[Test]
    public function test_outside_write_throws_logic_exception_in_non_production_before_any_dml_and_rolls_back_all(): void
    {
        $this->setScope('narrow');
        $sysPlayerId = $this->playerOnShard(2);

        $inserts = [];
        DB::listen(function ($query) use (&$inserts): void {
            if (stripos($query->sql, 'insert') === 0) {
                $inserts[] = $query->connectionName.': '.$query->sql;
            }
        });

        try {
            // shard2 のプレイヤーが、宣言なしで shard1 へ書く（testing は非本番）
            $this->writeTrx($this->makeUseCase(), $sysPlayerId, 'shard1');
            $this->fail('LogicException になるはず');
        } catch (LogicException $e) {
            $this->assertStringContainsString('shard1', $e->getMessage());
        }

        // DML は 1 本も出ておらず、行は残らない。BEGIN の集合は増えず、ROLLBACK は BEGIN した全接続（COMMIT は無い）
        $this->assertSame([], $inserts);
        $this->assertSame(0, $this->countTrx('shard1', $sysPlayerId));
        $this->assertSame(['system', 'shard2'], $this->connectionsOf('begin'));
        $this->assertSame(['system', 'shard2'], $this->connectionsOf('rollback'));
        $this->assertSame([], $this->connectionsOf('commit'));
    }

    #[Test]
    public function test_outside_write_does_not_throw_for_declared_connection(): void
    {
        $this->setScope('narrow');
        $sysPlayerId = $this->playerOnShard(2);

        $this->assertSame('done', $this->writeTrx($this->makeDeclaringUseCase(), $sysPlayerId, 'shard1'));
    }

    #[Test]
    public function test_outside_write_in_production_logs_error_begins_the_connection_and_continues(): void
    {
        $this->setScope('narrow');
        $this->app->detectEnvironment(fn () => 'production');
        $sysPlayerId = $this->playerOnShard(2);
        $this->captureErrors();

        $this->assertSame('done', $this->writeTrx($this->makeUseCase(), $sysPlayerId, 'shard1'));

        // 書き込みは成功する。後追いの shard1 は ROLLBACK・COMMIT の対象にも入る（COMMIT は system → shard の順のまま）
        $this->assertSame(1, $this->countTrx('shard1', $sysPlayerId));
        $this->assertSame(['system', 'shard2', 'shard1'], $this->connectionsOf('begin'));
        $this->assertSame(['system', 'shard2', 'shard1'], $this->connectionsOf('commit'));

        // Log::error は shard1 の初回の書き込みで 1 回だけ（後追い BEGIN 済みなので、PITR ログでは再び出ない）
        $this->assertCount(1, $this->errors);
        $this->assertSame(['shard1' => ['insert:trx_item']], $this->errors[0]['outside_writes']);
        $this->assertSame(['system', 'shard2'], $this->errors[0]['begun_connections']);
    }

    #[Test]
    public function test_outside_write_in_production_rolls_back_the_added_connection_too(): void
    {
        $this->setScope('narrow');
        $this->app->detectEnvironment(fn () => 'production');
        $sysPlayerId = $this->playerOnShard(2);

        // 後追い BEGIN（宣言外の shard1）のあとで失敗させ、増えた集合まで ROLLBACK されることを見る。
        // callback の中で flush() して shard1 の BEGIN を足し、そのあと例外を投げる
        $repository = app(TrxItemRepository::class);
        try {
            $this->makeUseCase()->executeWithTransaction(function () use ($repository, $sysPlayerId): void {
                $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'narrow_test_item', 'free_amount' => 1, 'paid_amount' => 0]);
                $item->exists = false;
                $repository->setConnection('shard1');
                $repository->setModel($item);
                // 即時 flush（DML の前に shard1 が BEGIN される）してから失敗する
                $this->app->make(QueryManagerInterface::class)->flush();
                throw new \RuntimeException('after flush');
            });
            $this->fail('例外が伝わるはず');
        } catch (\RuntimeException $e) {
            $this->assertSame('after flush', $e->getMessage());
        }

        $this->assertSame(['system', 'shard2', 'shard1'], $this->connectionsOf('begin'));
        $this->assertSame(['system', 'shard2', 'shard1'], $this->connectionsOf('rollback'));
        $this->assertSame([], $this->connectionsOf('commit'));
        $this->assertSame(0, $this->countTrx('shard1', $sysPlayerId));
    }

    // ---- sign_up ----

    /**
     * @return array{player_id: int, shard: string}
     */
    private function signUpAndFind(): array
    {
        $deviceId = 'narrow-test-'.uniqid();
        $response = $this->postJson('/api/auth/sign_up', [
            'device_id' => $deviceId,
            'device_info' => ['os' => 'iOS', 'os_version' => '17.0', 'model' => 'iPhone', 'app_version' => '1.0.0'],
        ]);
        $response->assertOk();

        $playerId = (int) DB::connection('system')->table('sys_player_device')->where('uuid', $deviceId)->value('sys_player_id');

        return ['player_id' => $playerId, 'shard' => $this->playerConnection($playerId)];
    }

    #[Test]
    public function test_sign_up_in_narrow_begins_the_assigned_shard_after_assignment_without_warnings(): void
    {
        $this->setScope('narrow');
        $this->captureErrors();
        $this->captureAllWarnings();

        $result = $this->signUpAndFind();

        // system で BEGIN し、割り当て直後に自分の shard を足す。全部 COMMIT され、他の shard は触れない
        $this->assertSame(['system', $result['shard']], $this->connectionsOf('begin'));
        $this->assertSame(['system', $result['shard']], $this->connectionsOf('commit'));
        // 宣言外の警告・エラーは出ない（非本番で LogicException にもなっていない = 200 で終わっている）
        $this->assertSame([], $this->errors);
        $this->assertSame([], $this->warnings);
        // 割り当てられた shard に、初期付与の trx が書かれている
        $this->assertGreaterThan(0, $this->countTrx($result['shard'], $result['player_id']));
    }

    #[Test]
    public function test_sign_up_in_detect_still_warns_as_known(): void
    {
        $this->setScope('detect');
        $this->captureAllWarnings();

        $this->signUpAndFind();

        // detect は BEGIN が全 shard のまま。sign_up の警告は既知（narrow の beginPlayerShard() が解消する）
        $this->assertNotSame([], $this->warnings);
    }

    #[Test]
    public function test_sign_up_failure_in_narrow_rolls_back_every_begun_connection(): void
    {
        $this->setScope('narrow');
        // 割り当ての後（後追い BEGIN の後）に初期付与が失敗する
        $this->app->bind(InitialGrantInterface::class, fn () => new class implements InitialGrantInterface
        {
            public function grant(int $sysPlayerId, string $platform): void
            {
                throw new \RuntimeException('grant failed');
            }
        });
        $deviceId = 'narrow-fail-'.uniqid();

        $response = $this->postJson('/api/auth/sign_up', [
            'device_id' => $deviceId,
            'device_info' => ['os' => 'iOS', 'os_version' => '17.0', 'model' => 'iPhone', 'app_version' => '1.0.0'],
        ]);

        $this->assertNotSame(200, $response->getStatusCode());
        $begun = $this->connectionsOf('begin');
        $this->assertCount(2, $begun);
        $this->assertSame('system', $begun[0]);
        // 後追いで BEGIN した shard も含め、BEGIN した全接続が ROLLBACK され、COMMIT は無い
        $this->assertSame($begun, $this->connectionsOf('rollback'));
        $this->assertSame([], $this->connectionsOf('commit'));
        // sys_player_device は（外側のテストトランザクションの中でも）ロールバックされて残らない
        $this->assertSame(0, DB::connection('system')->table('sys_player_device')->where('uuid', $deviceId)->count());
    }

    #[Test]
    public function test_begin_player_shard_before_assignment_throws(): void
    {
        $this->setScope('narrow');
        ApiSession::clearForTest();

        $useCase = new #[DoesNotReturnUpdatedResources('テスト')] class
        {
            use UseCaseTrait;

            public function run(): mixed
            {
                return $this->executeWithTransaction(function (): void {
                    $this->beginPlayerShard();
                });
            }
        };

        $this->expectException(LogicException::class);
        $useCase->run();
    }

    // ---- 後追い BEGIN と afterCommit（設計 4.5 の仮置き (3a) の回帰。保証ではなく、いまの挙動の固定） ----

    #[Test]
    public function test_job_dispatched_before_a_late_begin_fires_at_the_last_begun_connection_commit(): void
    {
        $this->setScope('narrow');
        $this->app->detectEnvironment(fn () => 'production');
        $sysPlayerId = $this->playerOnShard(2);
        $this->captureErrors();

        $this->recordJobFiringAmongCommits();

        $this->makeUseCase()->executeWithTransaction(function () use ($sysPlayerId): void {
            // 後追い BEGIN（宣言外の shard1）より前に dispatch する
            ScopeNarrowRecordingJob::dispatch();

            $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'narrow_test_item', 'free_amount' => 1, 'paid_amount' => 0]);
            $item->exists = false;
            app(TrxItemRepository::class)->setConnection('shard1');
            app(TrxItemRepository::class)->setModel($item);
        });

        // 固定する挙動（Laravel の DatabaseTransactionsManager::addCallback は dispatch 時点で最後に BEGIN した接続
        // = shard2 の記録に付く）: ジョブは shard2 の commit の中で発火する（コールバックの後に committed イベントが出るので、
        // 時系列では 'commit:shard2' の手前）。後追いの shard1 の commit より前になる。
        // 4.5 の (3a)。ロールバックされた操作の通知が出る窓が小さく残る（通知なしの UseCase には影響しない）
        $this->assertSame(['commit:system', 'job', 'commit:shard2', 'commit:shard1'], $this->firingTimeline);
    }

    #[Test]
    public function test_job_dispatched_in_declared_scope_fires_within_the_last_commit(): void
    {
        $this->setScope('narrow');
        $sysPlayerId = $this->playerOnShard(2);

        $this->recordJobFiringAmongCommits();

        // 宣言した接続（shard1）は callback より前に BEGIN 済みなので、通知は最後に BEGIN した shard1 の記録に付く
        $this->makeDeclaringUseCase()->executeWithTransaction(function () use ($sysPlayerId): void {
            ScopeNarrowRecordingJob::dispatch();
            $item = new TrxItem(['sys_player_id' => $sysPlayerId, 'mst_item_id' => 'narrow_test_item', 'free_amount' => 1, 'paid_amount' => 0]);
            $item->exists = false;
            app(TrxItemRepository::class)->setConnection('shard1');
            app(TrxItemRepository::class)->setModel($item);
        });

        // 最後の接続（shard1）の commit の中（'commit:shard1' の手前）で発火する = 全接続の commit が終わる直前
        $this->assertSame(['commit:system', 'commit:shard2', 'job', 'commit:shard1'], $this->firingTimeline);
    }

    private function recordJobFiringAmongCommits(): void
    {
        $this->firingTimeline = [];
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $e): void {
            $this->firingTimeline[] = 'commit:'.$e->connectionName;
        });
        ScopeNarrowRecordingJob::$onFire = function (): void {
            $this->firingTimeline[] = 'job';
        };
    }

    // ---- ログの捕捉 ----

    /**
     * 宣言外の書き込みの Log::error の context
     *
     * @var list<array<string, mixed>>
     */
    private array $errors = [];

    /**
     * write_transaction_scope の警告のメッセージ
     *
     * @var list<string>
     */
    private array $warnings = [];

    private function captureErrors(): void
    {
        $this->errors = [];
        Log::listen(function ($event): void {
            if ($event->level === 'error' && str_contains($event->message, 'BEGIN の対象外の接続へ書き込もう')) {
                $this->errors[] = $event->context;
            }
        });
    }

    private function captureAllWarnings(): void
    {
        $this->warnings = [];
        Log::listen(function ($event): void {
            if ($event->level === 'warning' && str_starts_with($event->message, 'write_transaction_scope')) {
                $this->warnings[] = $event->message;
            }
        });
    }
}

/**
 * afterCommit で発火するジョブ（発火の時点を記録する。キューは sync）
 */
class ScopeNarrowRecordingJob implements ShouldQueue
{
    use Dispatchable;

    public bool $afterCommit = true;

    /**
     * @var list<string>
     */
    public static array $fired = [];

    public static ?\Closure $onFire = null;

    public function handle(): void
    {
        self::$fired[] = 'fired';
        if (self::$onFire !== null) {
            (self::$onFire)();
        }
    }
}
