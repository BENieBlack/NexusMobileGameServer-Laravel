<?php

namespace App\Traits;

use App\Domain\DoesNotReturnUpdatedResources;
use App\Domain\ReturnsUpdatedResources;
use App\Domain\TransactionConnections;
use App\Persistence\ApiSession;
use App\Persistence\TransactionScope;
use Exception;
use Illuminate\Support\Facades\DB;
use LogicException;
use Nexus\Core\Pitr\Logger\ShardMapper;
use Nexus\Core\Tracing\SpanProbe;
use Nexus\Core\UnitOfWork\Contracts\QueryManagerInterface;
use ReflectionClass;
use Throwable;

trait UseCaseTrait
{
    /**
     * トランザクション付きでコールバックを実行
     *
     * 処理フロー：
     * 1. トランザクション開始（sys, trx, log を同時に）
     * 2. コールバックを実行（クエリはQueryManagerにキューイング）
     * 3. キューに溜まったクエリを実行（シャード DB（log_* を含む））
     * 4. すべてを同時にコミット（1つでも失敗したら全てロールバック）
     * 5. 通常ログをトランザクション外で実行（コミット後）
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
        // 使用する接続を収集（system + shard）
        $connections = $this->resolveActiveConnections();

        // すべてのトランザクションを同時に開始（PITR整合性保証）
        foreach ($connections as $conn) {
            DB::connection($conn)->beginTransaction();
        }

        $queryManager = app()->make(QueryManagerInterface::class);

        // detect のときだけ、flush で突き合わせる「絞った場合の対象」を渡す（all では何もしない）
        $previousAudit = $this->startWriteScopeAudit($queryManager);

        try {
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

            // すべてを同時にコミット（完全な整合性保証）
            foreach ($connections as $conn) {
                DB::connection($conn)->commit();
            }

        } catch (Throwable $e) {
            \Log::error('Transaction failed in UseCase', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            // すべてをロールバック（シャード DB（log_* と PITR））
            foreach ($connections as $conn) {
                try {
                    DB::connection($conn)->rollBack();
                } catch (Exception $rollbackException) {
                    \Log::emergency('Rollback failed', [
                        'connection' => $conn,
                        'error' => $rollbackException->getMessage(),
                    ]);
                }
            }

            // ロールバックした分は、レスポンスに返さない
            $queryManager->discardUpdatedResources();

            throw $e;
        } finally {
            // QueryManager は scoped。この UseCase の監査設定を、次の処理に残さない
            // （入れ子・再入でも、外側の設定に戻す）
            if ($previousAudit !== null) {
                $queryManager->setWriteScopeAudit($previousAudit['allowed'], $previousAudit['use_case']);
            }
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
     * `detect` のとき、QueryManager に「絞った場合の BEGIN の対象」を渡して監査を始める
     *
     * BEGIN / COMMIT は変えない（全 shard のまま）。flush 側が、この対象に無い接続への書き込みを
     * Log::warning に記録するだけ。`all`（既定）・`narrow`（未実装）では何もしない。
     * 監査の準備で失敗しても業務を止めない（警告を残して監査をやめる）。監査を始めたら、始める前の状態を返す（終わりに戻す。始めなかったら null）。
     * sign_up は detect で毎回警告になるのが期待挙動（設計 4.3）: BEGIN の時点では system のみが対象で、
     * callback 内で割り当てた自分の shard への書き込みが対象外に見える。PR 3 の beginPlayerShard() で解消する。
     *
     * @return array{allowed: array<int, string>|null, use_case: string}|null
     */
    private function startWriteScopeAudit(QueryManagerInterface $queryManager): ?array
    {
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
