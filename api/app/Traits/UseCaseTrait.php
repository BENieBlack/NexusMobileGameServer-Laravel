<?php

namespace App\Traits;

use App\Domain\DoesNotReturnUpdatedResources;
use App\Domain\ReturnsUpdatedResources;
use App\Domain\TransactionConnections;
use App\Persistence\ApiSession;
use App\Persistence\DirectWriteGuard;
use App\Persistence\TransactionScope;
use Exception;
use Illuminate\Support\Facades\DB;
use LogicException;
use Nexus\Core\Pitr\Logger\ShardMapper;
use Nexus\Core\Tracing\SpanProbe;
use Nexus\Core\UnitOfWork\Contracts\QueryManagerInterface;
use NexusTidb\Support\TidbMode;
use ReflectionClass;
use Throwable;

trait UseCaseTrait
{
    /**
     * 今の executeWithTransaction() で BEGIN した接続（BEGIN した順。後追い BEGIN も含む）
     *
     * @var array<int, string>
     */
    private array $txConnections = [];

    /**
     * 今の executeWithTransaction() が narrow（絞った集合）で動いているか
     */
    private bool $txNarrowed = false;

    /**
     * トランザクション付きでコールバックを実行
     *
     * 処理フロー：
     * 1. トランザクション開始（対象の接続は config('database.pitr.transaction_scope') で決まる。
     *    all/detect: system と全 shard。narrow: system ＋ 自分の shard ＋ #[TransactionConnections] で宣言した接続）
     * 2. コールバックを実行（クエリはQueryManagerにキューイング）
     * 3. キューに溜まったクエリを実行（業務テーブルと PITR ログ。シャード DB（log_* を含む））
     * 4. 通常ログ（log_*）を同じトランザクション内で実行
     * 5. すべてを同時にコミット（1つでも失敗したら全てロールバック）
     *
     * narrow で宣言外の接続へ書こうとしたとき（DML の前に検出）: 非本番は LogicException（全接続をロールバック）、
     * 本番は Log::error ＋ その接続で BEGIN を足して続行（ROLLBACK・COMMIT も増えた集合で行う）。
     * 設計: docs/design/write-transaction-shard-narrowing.md の 4.1（宣言外の検出）・4.5（BEGIN・COMMIT の順序と afterCommit）・9 節 4（決定: 非本番は例外、本番は BEGIN を足して続行）。
     *
     * @param  callable  $callback  実行するビジネスロジック
     * @return mixed コールバックの戻り値（HasUpdatedResources を使う Response なら、更新した trx を付けて返す）
     *
     * @throws Exception|Throwable トランザクション実行中にエラーが発生した場合
     */
    public function executeWithTransaction(callable $callback): mixed
    {
        // 区間の計測（開発用。無効なときは null のまま何もしない）
        $leave = SpanProbe::enter('transaction', static::class, 'executeWithTransaction');

        try {
            return $this->runTransaction($callback);
        } finally {
            SpanProbe::leave($leave);
        }
    }

    /**
     * 読み取り専用でコールバックを実行（トランザクションを張らない）
     *
     * 処理フロー：
     * 1. BEGIN せずにコールバックを実行（読み取りは各接続の自動コミットで行う）
     * 2. 戻り値をそのまま返す（flush / execAllLogs / COMMIT も呼ばない）
     * 3. 書き込みがキューに積まれていたら誤用として検知し、キューを捨てる
     *    - 非本番: LogicException（テスト・開発で気づけるようにする）
     *    - 本番: 例外にせず Log::error を 1 回出す。キューは捨てるので書き込みは起きない
     *      （読み取りの結果は返せるので、利用者に影響させない安全側）
     *
     * いつ使うか: 読み取りだけの UseCase（SELECT のみ。updated_resources も返さない）。
     * 全接続の BEGIN/COMMIT を省ける。
     * 使ってはいけないとき: 書き込み（setModel・softDeleteModel・hardDeleteModel・Service 経由の書き込み・
     * log_* の記録）や行ロック（selectXxxForUpdate）があるとき。これらは executeWithTransaction() を使う。
     * 行ロックはトランザクションが無いと assertInTransactionForLock() が例外にする（そのまま伝わる）。
     * 検知できるのは QueryManager に積む書き込みだけ。DB::table() の直接書き込み・Eloquent の直接保存・
     * Redis/Cache への書き込み・ジョブ/イベントの発行は検知しない。読み取り専用の中でこれらを呼ばないこと。
     * callback が例外を投げたときも、積まれた書き込みがあれば捨てて Log::warning を 1 回出し、元の例外を再送出する。
     * 複数の SELECT のスナップショットは揃わない（表示用の読み取りで許容できるときだけ使う）。
     *
     * @param  callable  $callback  実行する読み取りのビジネスロジック
     * @return mixed コールバックの戻り値
     *
     * @throws LogicException 書き込みが積まれていた場合（本番を除く）
     * @throws Throwable コールバックが投げた例外（そのまま伝える）
     */
    public function executeReadOnly(callable $callback): mixed
    {
        // transaction 区間は作らない（controller / usecase の区間は _BaseController が作る）
        $queryManager = app()->make(QueryManagerInterface::class);

        try {
            $result = $callback();
        } catch (Throwable $e) {
            // 例外の前に積まれた書き込みがあっても、後のリクエスト処理に残さない。
            // 誤用の手がかりとして警告だけ残し、元の例外を優先して再送出する
            if ($queryManager->hasPendingWrites()) {
                $queryManager->clear();
                \Log::warning(static::class.' は executeReadOnly() の中で書き込みを積んだまま例外になりました。書き込みは捨てました。', [
                    'error' => $e->getMessage(),
                ]);
            }

            throw $e;
        }

        if ($queryManager->hasPendingWrites()) {
            // 書き込みは実行されないので、捨てて状態を残さない
            $queryManager->clear();

            $message = static::class.' は executeReadOnly() の中で書き込みを積みました。'
                .'書き込みや行ロックがあるなら executeWithTransaction() を使ってください。';

            if (! app()->isProduction()) {
                throw new LogicException($message);
            }

            \Log::error($message);
        }

        return $result;
    }

    /**
     * executeWithTransaction() の本体（区間で包むために分けている）
     *
     * @throws Exception|Throwable
     */
    private function runTransaction(callable $callback): mixed
    {
        // 再入（同じインスタンスの入れ子）でも外側の状態に戻せるよう、この実行の状態を退避する
        $previousConnections = $this->txConnections;
        $previousNarrowed = $this->txNarrowed;

        // narrow: system ＋ 自分の shard ＋ 宣言。それ以外（all・detect・TiDB）: system + 全 shard
        $this->txNarrowed = $this->usesNarrowedScope();
        $connections = $this->txNarrowed ? $this->resolveNarrowedConnections() : $this->resolveActiveConnections();

        $queryManager = app()->make(QueryManagerInterface::class);

        // BEGIN した接続を持つ。後追い BEGIN（beginPlayerShard・宣言外の安全側）は、BEGIN した直後にここへ足す。
        // COMMIT・ROLLBACK は、後追いで増えた集合を、BEGIN した順（system → shard → 後追い）で行う（設計 4.5 の規則 (2)(4)）
        $this->txConnections = [];

        // すべてのトランザクションを同時に開始（PITR整合性保証）
        // 途中で失敗したら、BEGIN 済みの分を戻してから伝える（narrow・all 共通）
        try {
            foreach ($connections as $conn) {
                $this->beginConnection($conn);
            }
        } catch (Throwable $e) {
            $this->rollBackConnections();
            $this->txConnections = $previousConnections;
            $this->txNarrowed = $previousNarrowed;

            throw $e;
        }

        // 監査の設定を始める前の状態（try の中で設定する。finally で戻す。始めなかったら null）
        $previousAudit = null;
        $guardEntered = false;

        try {
            // detect / narrow のとき、flush で突き合わせる「絞った場合の対象」を渡す（all では何もしない）。
            // BEGIN の後の処理なので、失敗しても BEGIN 済みの接続が漏れないよう try の内側に置く
            // （失敗すれば catch が BEGIN 済みの全接続を ROLLBACK する）
            $previousAudit = $this->startWriteScopeAudit($queryManager);

            // QueryManager を通らない直接書き込み（DB::table() など）の検査も始める（detect / narrow のみ）
            $guardEntered = $this->startDirectWriteGuard();

            // コールバックを実行（クエリはQueryManagerにキューイングされる）
            $result = $callback();

            /**
             * すべてのクエリをフラッシュ（シャード DB（log_* と PITRログ））
             * PITRログも同一トランザクション内で実行される
             */
            $queryManager->flush();

            // 通常ログも同一トランザクション内で実行する
            // （ビジネスデータとログの整合性を保証し、片方だけ残る状態を防ぐ）
            $queryManager->execAllLogs();

            // すべてを同時にコミット（完全な整合性保証）。後追い BEGIN を含む、BEGIN した順。
            // COMMIT のコールバック（afterCommit の sync ジョブなど）の書き込みは、この UseCase の書き込みではないので、
            // 直接書き込みの検査を止めて通す。
            // 止めるのは COMMIT の間だけ。afterRollBack のコールバックの書き込みは検査の対象のまま
            // （違反なら本番は Log::error のみ。ROLLBACK は catch 節で行い、ここでは止めない）
            app()->make(DirectWriteGuard::class)->suspended(function (): void {
                foreach ($this->txConnections as $conn) {
                    DB::connection($conn)->commit();
                }
            });

        } catch (Throwable $e) {
            \Log::error('Transaction failed in UseCase', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            // すべてをロールバック（シャード DB（log_* と PITR））。後追い BEGIN で増えた接続も戻す
            $this->rollBackConnections();

            // ロールバックした分は、レスポンスに返さない
            $queryManager->discardUpdatedResources();

            throw $e;
        } finally {
            // QueryManager は scoped。この UseCase の監査設定を、次の処理に残さない
            // （入れ子・再入でも、外側の設定に戻す）
            if ($guardEntered) {
                app()->make(DirectWriteGuard::class)->leave();
            }

            if ($previousAudit !== null) {
                $queryManager->setWriteScopeAudit($previousAudit['allowed'], $previousAudit['use_case'], $previousAudit['on_outside']);
            }

            $this->txConnections = $previousConnections;
            $this->txNarrowed = $previousNarrowed;
        }

        $updatedResources = $queryManager->pullUpdatedResources();

        // Response が ReturnsUpdatedResources なら、コミットした更新（trx_item_list など）を付ける
        if ($result instanceof ReturnsUpdatedResources) {
            return $result->withUpdatedResources($updatedResources);
        }

        // 更新したのに返す先が無いのは、返し忘れ。開発・テスト環境では気づけるよう例外にする
        // （コミット済みなので、本番では例外にせず、そのまま捨てる）
        if (! $updatedResources->isEmpty() && ! app()->isProduction() && ! $this->declaresNoUpdatedResources()) {
            throw new LogicException(
                static::class.' は trx を更新しましたが、Response が updated_resources を返しません。'
                .'Response に HasUpdatedResources を使い ReturnsUpdatedResources を実装するか、'
                .'返さない理由を #[DoesNotReturnUpdatedResources] で宣言してください。'
            );
        }

        return $result;
    }

    /**
     * `detect` / `narrow` のとき、QueryManager に「絞った場合の BEGIN の対象」を渡して監査を始める
     *
     * - detect: BEGIN / COMMIT は変えない（全 shard のまま）。flush 側が、この対象に無い接続への書き込みを
     *   Log::warning に記録するだけ。監査の準備で失敗しても業務を止めない（警告を残して監査をやめる）。
     *   sign_up は narrow なら beginPlayerShard() で警告が出ない（設計 4.3）。detect では毎回警告になる（既知）。
     * - narrow: 対象外の接続への書き込みは、flush が DML を出す前に handleOutsideWrite() を呼ぶ（例外 or BEGIN を足して続行）。
     *   narrow の準備の失敗は握らない（握ると対象外への書き込みが自動コミットされうる）。
     * - all（既定）・narrow でも TiDB のときは何もしない。
     *
     * 監査を始めたら、始める前の状態を返す（終わりに戻す。始めなかったら null）。
     *
     * @return array{allowed: array<int, string>|null, use_case: string, on_outside: \Closure|null}|null
     */
    private function startWriteScopeAudit(QueryManagerInterface $queryManager): ?array
    {
        if ($this->txNarrowed) {
            // narrow の対象は BEGIN した集合そのもの（宣言・後追いも含む）
            return $queryManager->setWriteScopeAudit(
                $this->txConnections,
                static::class,
                fn (array $writes) => $this->handleOutsideWrite($writes),
            );
        }

        if (TransactionScope::fromConfig() !== TransactionScope::Detect) {
            return null;
        }

        try {
            return $queryManager->setWriteScopeAudit($this->resolveNarrowedConnections(), static::class);
        } catch (Throwable $e) {
            \Log::warning('write_transaction_scope(detect): 絞った場合の対象を求められなかったため、監査しません', [
                'use_case' => static::class,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * `detect` / `narrow` のとき、QueryManager を通らない直接書き込みの検査（DB::listen）を始める
     *
     * - narrow: 「BEGIN した接続の集合」（後追い BEGIN を含む実際の集合）に無い system・shard への書き込みを違反とする。
     *   非本番は LogicException、本番は Log::error（SQL 実行後の検出。後追い BEGIN はしない）。
     * - detect: 「絞っていたら対象外になる接続」（resolveNarrowedConnections()）に無い接続への書き込みを Log::warning する。
     * - all（既定）・TiDB の narrow は何もしない。detect の準備の失敗は、業務を止めず検査をやめる。
     *
     * 始めたら true（finally で DirectWriteGuard::leave() する）。仕組みと限界は DirectWriteGuard を参照。
     */
    private function startDirectWriteGuard(): bool
    {
        $guard = app()->make(DirectWriteGuard::class);

        if ($this->txNarrowed) {
            $guard->enter(static::class, fn (): array => $this->txConnections, true);

            return true;
        }

        if (TransactionScope::fromConfig() !== TransactionScope::Detect) {
            return false;
        }

        try {
            $allowed = $this->resolveNarrowedConnections();
        } catch (Throwable) {
            // QueryManager 側の監査が警告を出す。ここでは検査をやめる
            return false;
        }

        $guard->enter(static::class, static fn (): array => $allowed, false);

        return true;
    }

    /**
     * narrow で BEGIN の対象外の接続へ書き込もうとしたとき（DML の前）の処理
     *
     * - 非本番（testing・local・staging など。`app()->isProduction()` でない環境）: LogicException。
     *   宣言漏れをテスト・開発で見つける。例外は runTransaction() の catch で全接続をロールバックする（DML は 1 本も出ていない）。
     * - 本番: Log::error ＋ その接続で BEGIN を足して続行（業務を止めない安全側。設計 9 節 4 の (a)）。
     *   足した接続は COMMIT・ROLLBACK の対象になる。afterCommit のジョブの発火が最後の commit より前になりうる（設計 4.5 の (3a)。仮置き）。
     *
     * @param  array<string, array<int, string>>  $writes  接続名 → 「種類:テーブル」の一覧
     *
     * @throws LogicException 本番以外
     */
    private function handleOutsideWrite(array $writes): void
    {
        $message = static::class.' は executeWithTransaction() の BEGIN の対象外の接続へ書き込もうとしました（'
            .implode(', ', array_keys($writes)).'）。'
            .'他の shard へ書く必要があるなら、設計変更として扱い #[TransactionConnections] で宣言してください。';

        if (! app()->isProduction()) {
            throw new LogicException($message);
        }

        \Log::error($message, [
            'use_case' => static::class,
            'begun_connections' => $this->txConnections,
            'outside_writes' => $writes,
        ]);

        foreach (array_keys($writes) as $connection) {
            $this->beginAdditionalConnection($connection);
        }
    }

    /**
     * sign_up 用: 割り当てた自分の shard の接続で、BEGIN を足す（設計 4.3）
     *
     * 認証前・sign_up は BEGIN の時点でプレイヤーが不明（system のみ）。callback の中で shard を割り当て、
     * ApiSession::setSysPlayerId() した直後にこれを呼ぶ。narrow でなければ（全接続を BEGIN 済みなので）何もしない。
     * 割り当て前（ApiSession にプレイヤーが無い）に呼ぶと LogicException。
     * この UseCase の通知（afterCommit）は後追い BEGIN の前に dispatch しないこと（設計 4.5）。
     *
     * @throws LogicException プレイヤーが未設定のとき
     */
    protected function beginPlayerShard(): void
    {
        if (! ApiSession::hasSysPlayerId()) {
            throw new LogicException(static::class.': beginPlayerShard() は shard の割り当てと ApiSession::setSysPlayerId() の後に呼んでください。');
        }

        if (! $this->txNarrowed) {
            return;
        }

        $this->beginAdditionalConnection(ApiSession::resolveConnectionName());
    }

    /**
     * narrow で動いているか（フラグが narrow で、TiDB ではない）
     *
     * TiDB は常に shard1 の単一接続で絞る意味が無く、設計 9 節 9 が未決なので、安全側として all と同じ動きにする。
     */
    private function usesNarrowedScope(): bool
    {
        return TransactionScope::fromConfig() === TransactionScope::Narrow && ! TidbMode::isEnabled();
    }

    /**
     * 接続で BEGIN し、BEGIN した接続として控える
     */
    private function beginConnection(string $connection): void
    {
        DB::connection($connection)->beginTransaction();
        $this->txConnections[] = $connection;
    }

    /**
     * 後追いで BEGIN を足す（BEGIN 済みなら何もしない）。QueryManager の監査の対象にも加える
     */
    private function beginAdditionalConnection(string $connection): void
    {
        if (! in_array($connection, $this->txConnections, true)) {
            $this->beginConnection($connection);
        }

        app()->make(QueryManagerInterface::class)->allowWriteScopeConnection($connection);
    }

    /**
     * BEGIN した全接続をロールバックする（1 本の失敗で他を止めない）
     */
    private function rollBackConnections(): void
    {
        foreach ($this->txConnections as $conn) {
            try {
                DB::connection($conn)->rollBack();
            } catch (Exception $rollbackException) {
                \Log::emergency('Rollback failed', [
                    'connection' => $conn,
                    'error' => $rollbackException->getMessage(),
                ]);
            }
        }
    }

    /**
     * 絞った場合の BEGIN の対象（system ＋ 自分の shard ＋ UseCase が宣言した接続）
     *
     * プレイヤーが不明なとき（認証前・コンソール・sign_up の割り当て前。ApiSession に未設定）は
     * 自分の shard が無いので system のみ（設計 4.3）。
     * 順序は設計 4.5 の規則 (1)（system → 自分の shard → 宣言した接続）に合わせる。
     *
     * @return array<int, string>
     */
    private function resolveNarrowedConnections(): array
    {
        $connections = ['system'];

        if (ApiSession::hasSysPlayerId()) {
            $connections[] = ApiSession::resolveConnectionName();
        }

        foreach ((new ReflectionClass(static::class))->getAttributes(TransactionConnections::class) as $attribute) {
            foreach ($attribute->newInstance()->connections as $declared) {
                $connections[] = $declared;
            }
        }

        return array_values(array_unique($connections));
    }

    /**
     * updated_resources を返さないと宣言している UseCase か
     */
    private function declaresNoUpdatedResources(): bool
    {
        return (new ReflectionClass(static::class))->getAttributes(DoesNotReturnUpdatedResources::class) !== [];
    }

    /**
     * キューに積んだクエリを即座に実行する
     *
     * INSERTで採番された主キーをレスポンス生成などで直後に参照する必要がある
     * 場合にのみ使用する。executeWithTransaction()のトランザクション内で
     * 呼ばれる前提であり、失敗時はまとめてロールバックされる。
     */
    protected function flushQueue(): void
    {
        app()->make(QueryManagerInterface::class)->flush();
    }

    /**
     * アクティブな接続を取得
     *
     * system + 各 shardN + 各 shardN（log_* 用の接続名は shardN と同名のため、同じ接続が 2 回入る）
     *
     * @return array<string>
     */
    private function resolveActiveConnections(): array
    {
        $connections = ['system'];

        // シャード DB 接続を追加（環境変数で制御可能）
        $shardConnections = config('database.pitr.active_shard_connections', ['shard1']);

        foreach ($shardConnections as $shardConn) {
            $connections[] = $shardConn;

            // 対応するlog_*の接続（shardNと同名）を追加
            try {
                $logConn = ShardMapper::resolveLogConnection($shardConn);
                $connections[] = $logConn;
            } catch (\InvalidArgumentException $e) {
                // log_* の接続のマッピングがない場合はスキップ
                \Log::warning('log_* connection mapping not found for PITR', [
                    'shard_connection' => $shardConn,
                ]);
            }
        }

        return $connections;
    }
}
