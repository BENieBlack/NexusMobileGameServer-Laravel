<?php

namespace Nexus\Core\UnitOfWork\Persistence;

use Nexus\Core\Models\Shard\_BaseLog;
use Nexus\Core\Pitr\DataTransferObjects\ChangeLog;
use Nexus\Core\Pitr\Logger\ShardMapper;
use Nexus\Core\Pitr\Logger\TrxChangeLogger;
use Nexus\Core\Repositories\_BaseRepositoryInterface;
use Nexus\Core\Repositories\Shard\_BaseLogRepository;
use Nexus\Core\Repositories\Shard\_BaseTrxRepository;
use Nexus\Core\UnitOfWork\Contracts\QueryManagerInterface;
use Nexus\Core\UnitOfWork\Persistence\QueryManager\BatchExecutor;
use Nexus\Core\UnitOfWork\Persistence\QueryManager\OperationCollector;
use Nexus\Core\UnitOfWork\UpdatedResources;

/**
 * QueryManager
 *
 * 全データベース（trx, sys, log）への変更を溜め込み、一括で実行する
 * Unit of Work パターンの実装
 *
 * - Trx: バッチINSERT、INSERT/UPDATE/DELETE対応
 * - System: sys_playerのみ個別INSERT（IDを取得）、その他はバッチINSERT、INSERT/UPDATE/DELETE対応
 * - Log: バッチINSERT、INSERTのみ、課金ログと通常ログを分離
 */
class QueryManager implements QueryManagerInterface
{
    /**
     * 登録されたRepositoryのリスト
     *
     * @var array<_BaseRepositoryInterface>
     */
    private array $repositories = [];

    /**
     * 課金関連のログRepositoryのリスト
     *
     * @var array<_BaseLogRepository<_BaseLog>>
     */
    private array $purchaseLogRepositories = [];

    /**
     * この処理でINSERT / UPDATEしたモデル（ReturnedAsUpdatedResource を実装したものだけ）（コミット後にレスポンスへ返す）
     */
    private UpdatedResources $updatedResources;

    private OperationCollector $operationCollector;

    private BatchExecutor $batchExecutor;

    /**
     * 書き込み先の監査で許す接続（null なら監査しない）。setWriteScopeAudit() を参照
     *
     * @var array<int, string>|null
     */
    private ?array $auditAllowedConnections = null;

    private string $auditUseCase = '';

    /**
     * 対象外の書き込みを見つけたときに呼ぶ処理（narrow。null なら detect として警告するだけ）
     *
     * 呼ばれるのは DML を出す前。例外を投げれば書き込みは止まる。投げずに戻れば、
     * その接続を対象に加えて続行する（呼び出し側が BEGIN を足したことを前提にする）。
     */
    private ?\Closure $auditOnOutside = null;

    /**
     * flush() / execAllLogs() / execPurchaseQuery() の実行中の深さ（0 なら実行中でない）
     */
    private int $batchDepth = 0;

    public function __construct()
    {
        $this->operationCollector = new OperationCollector;
        $this->batchExecutor = new BatchExecutor;
        $this->updatedResources = new UpdatedResources;
    }

    /**
     * Repositoryを登録する
     *
     * @param  _BaseRepositoryInterface  $repository
     * @param  bool  $isPurchaseLog  課金関連のログかどうか（LogRepositoryの場合のみ使用）
     * @return void
     */
    public function registerRepository(_BaseRepositoryInterface $repository, bool $isPurchaseLog = false): void
    {
        // 重複登録を防ぐ（同じインスタンスは1回のみ登録）
        $hash = spl_object_hash($repository);

        // LogRepositoryで課金ログの場合は別リストに登録
        if ($repository instanceof _BaseLogRepository && $isPurchaseLog) {
            if (! isset($this->purchaseLogRepositories[$hash])) {
                $this->purchaseLogRepositories[$hash] = $repository;
            }
        } else {
            if (! isset($this->repositories[$hash])) {
                $this->repositories[$hash] = $repository;
            }
        }
    }

    /**
     * 課金関連のログのみを実行する
     * トランザクション内で呼び出される
     *
     * write_transaction_scope の監査（detect）の対象外。app からの呼び出しは無く（テストのみ）、
     * runTransaction() の外で呼ばれる経路。課金ログは execAllLogs() でも監査される
     *
     * @return void
     *
     * @throws \Exception
     */
    public function execPurchaseQuery(): void
    {
        $this->whileExecutingBatch(function (): void {
            // 課金ログのバッチINSERTを実行
            $logInserts = $this->operationCollector->collectLogs($this->purchaseLogRepositories);
            $this->batchExecutor->executeLogInserts($logInserts);

            // 課金ログRepositoryのキューをクリア
            foreach ($this->purchaseLogRepositories as $repository) {
                $repository->clearQueue();
            }

            $this->purchaseLogRepositories = [];
        });
    }

    public function isExecutingBatch(): bool
    {
        return $this->batchDepth > 0;
    }

    /**
     * QueryManager が DML を出している間だけ isExecutingBatch() を true にする（例外・入れ子でも戻す）
     */
    private function whileExecutingBatch(callable $execute): void
    {
        $this->batchDepth++;

        try {
            $execute();
        } finally {
            $this->batchDepth--;
        }
    }

    /**
     * 溜め込んだ全てのモデルを実行する（ログを除く）
     * 各Repositoryからモデルを取り出し、実行時にINSERT/UPDATEを判定
     *
     * @return void
     *
     * @throws \Exception
     */
    public function execAllQuery(): void
    {
        $this->whileExecutingBatch(fn () => $this->execAllQueryBody());
    }

    private function execAllQueryBody(): void
    {
        // 操作を収集
        $operations = $this->operationCollector->collect($this->repositories);

        // detect: DML を出す前に、絞っていたら対象外になる書き込み先を記録する（監査しないときは何もしない）
        $this->runAuditSafely(fn () => $this->auditOperations($operations));

        // 各操作を実行（ログ以外）
        $this->batchExecutor->executeInserts($operations['inserts']);
        $this->batchExecutor->executeUpdates($operations['updates']);
        $this->batchExecutor->executeDeletes($operations['deletes']);

        // 更新したモデルを、レスポンス用に控える
        $this->updatedResources->recordOperations($operations);

        // PITRログをシャード DB に記録（同一トランザクション内で実行）
        $this->flushPitrLogs();

        // ログはトランザクション外で実行するため、ここでは実行しない
        // $operations['logs'] は execAllLogs() で処理される

        // クリア（ログリポジトリは残す）
        $this->clearExceptLogs();
    }

    /**
     * ここまでに更新したモデルを取り出す（取り出すと空に戻る）
     *
     * コミット後に呼ぶ。複数回の flush() の分も、まとめて入っている。
     */
    public function pullUpdatedResources(): UpdatedResources
    {
        $updatedResources = $this->updatedResources;
        $this->updatedResources = new UpdatedResources;

        return $updatedResources;
    }

    /**
     * 控えた更新を捨てる（ロールバックしたとき）
     */
    public function discardUpdatedResources(): void
    {
        $this->updatedResources = new UpdatedResources;
    }

    /**
     * PITRログをシャード DB に記録（同一トランザクション内で実行）
     *
     * @return void
     */
    private function flushPitrLogs(): void
    {
        try {
            $trxChangeLogger = app()->make(TrxChangeLogger::class);
            $allPitrLogs = [];

            // 全TrxRepositoryからPITRログを収集
            foreach ($this->repositories as $repository) {
                if ($repository instanceof _BaseTrxRepository) {
                    $pitrLogs = $repository->getPitrLogQueue();
                    if (! empty($pitrLogs)) {
                        $allPitrLogs = array_merge($allPitrLogs, $pitrLogs);
                    }
                }
            }

            // シャード DB にバッチ記録（同一トランザクション内）
            if (! empty($allPitrLogs)) {
                $this->runAuditSafely(fn () => $this->auditPitrLogs($allPitrLogs));
                $trxChangeLogger->logBatch($allPitrLogs);
            }

            // PITRログキューをクリア
            foreach ($this->repositories as $repository) {
                if ($repository instanceof _BaseTrxRepository) {
                    $repository->clearPitrLogQueue();
                }
            }

        } catch (\Exception $e) {
            // PITRログ記録失敗は致命的エラー（トランザクション全体を失敗させる）
            \Log::error('Failed to write PITR logs (critical)', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e; // トランザクションをロールバックさせる
        }
    }

    /**
     * ログのみを実行する（トランザクション内で呼び出される）
     *
     * ビジネスデータと同一トランザクションで実行するため、
     * ログの書き込みに失敗した場合は例外を再送出してロールバックさせる。
     *
     * @return void
     *
     * @throws \Throwable
     */
    public function execAllLogs(): void
    {
        $this->whileExecutingBatch(fn () => $this->execAllLogsBody());
    }

    private function execAllLogsBody(): void
    {
        try {
            // 通常ログRepositoryから収集
            $operations = $this->operationCollector->collect($this->repositories);
            $logInserts = $this->operationCollector->collectLogs($operations['logs']);

            // 課金ログRepositoryから収集
            $purchaseLogInserts = $this->operationCollector->collectLogs($this->purchaseLogRepositories);

            // detect: DML を出す前に、絞っていたら対象外になる書き込み先を記録する
            $this->runAuditSafely(fn () => $this->auditLogInserts([...$logInserts, ...$purchaseLogInserts]));

            // 両方を実行
            $this->batchExecutor->executeLogInserts($logInserts);
            $this->batchExecutor->executeLogInserts($purchaseLogInserts);

            // ログRepositoryをクリア
            foreach ($operations['logs'] as $repository) {
                $repository->clearQueue();
            }
            foreach ($this->purchaseLogRepositories as $repository) {
                $repository->clearQueue();
            }

            // 課金ログリポジトリリストをクリア
            $this->purchaseLogRepositories = [];

        } catch (\Throwable $e) {
            // 同一トランザクション内で実行しているため、失敗時は全体をロールバックさせる
            \Log::error('Failed to write logs (critical)', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    public function setWriteScopeAudit(?array $allowedConnections, string $useCase = '', ?\Closure $onOutside = null): array
    {
        $previous = [
            'allowed' => $this->auditAllowedConnections,
            'use_case' => $this->auditUseCase,
            'on_outside' => $this->auditOnOutside,
        ];

        $this->auditAllowedConnections = $allowedConnections;
        $this->auditUseCase = $useCase;
        $this->auditOnOutside = $onOutside;

        return $previous;
    }

    public function allowWriteScopeConnection(string $connection): void
    {
        if ($this->auditAllowedConnections === null) {
            return;
        }

        if (! in_array($connection, $this->auditAllowedConnections, true)) {
            $this->auditAllowedConnections[] = $connection;
        }
    }

    /**
     * 監査の処理を、失敗しても業務を止めない形で呼ぶ
     *
     * detect は「記録するだけ」の約束なので、突き合わせやログ書き込みの失敗は握って監査を諦める
     * （この処理の残りの監査を止める）。握ったことは最小限に記録するが、その記録の失敗も投げない。
     */
    private function runAuditSafely(callable $audit): void
    {
        // narrow は「止める・BEGIN を足す」ための突き合わせなので、失敗を握らず伝える
        // （握ると、対象外への書き込みが自動コミットで確定してしまう）
        if ($this->auditOnOutside !== null) {
            $audit();

            return;
        }

        try {
            $audit();
        } catch (\Throwable $e) {
            $this->auditAllowedConnections = null;

            try {
                \Log::warning('write_transaction_scope(detect): 監査に失敗したため、この処理の監査をやめます', [
                    'use_case' => $this->auditUseCase,
                    'error' => $e->getMessage(),
                ]);
            } catch (\Throwable) {
                // ログの書き込みに失敗しても、業務は止めない
            }
        }
    }

    /**
     * INSERT / UPDATE / DELETE の書き込み先を監査する
     *
     * @param  array{inserts: array<string, array{connection: string, table: string}>, updates: array<int, array{connection: string, table: string}>, deletes: array<int, array{connection: string, table: string}>}  $operations
     */
    private function auditOperations(array $operations): void
    {
        if ($this->auditAllowedConnections === null) {
            return;
        }

        $outside = [];
        foreach (['insert' => $operations['inserts'], 'update' => $operations['updates'], 'delete' => $operations['deletes']] as $kind => $items) {
            foreach ($items as $item) {
                $this->collectOutside($outside, $item['connection'], $kind, $item['table']);
            }
        }

        $this->warnOutside($outside);
    }

    /**
     * 通常ログ・課金ログの INSERT の書き込み先を監査する
     *
     * @param  array<int|string, array{connection: string, table: string}>  $logInserts
     */
    private function auditLogInserts(array $logInserts): void
    {
        if ($this->auditAllowedConnections === null) {
            return;
        }

        $outside = [];
        foreach ($logInserts as $item) {
            $this->collectOutside($outside, $item['connection'], 'log', $item['table']);
        }

        $this->warnOutside($outside);
    }

    /**
     * PITR ログの書き込み先を監査する（書き込み先は TrxChangeLogger と同じく ShardMapper で解決する）
     *
     * @param  array<int, ChangeLog>  $pitrLogs
     */
    private function auditPitrLogs(array $pitrLogs): void
    {
        if ($this->auditAllowedConnections === null) {
            return;
        }

        $outside = [];
        foreach ($pitrLogs as $dto) {
            try {
                $connection = ShardMapper::resolveLogConnection($dto->getShardConnection());
            } catch (\InvalidArgumentException) {
                // 不正な接続名は logBatch() が弾くので、ここでは数えない
                continue;
            }
            $this->collectOutside($outside, $connection, 'pitr_log', 'log_change_trx');
        }

        $this->warnOutside($outside);
    }

    /**
     * 許可外の接続なら、接続ごとに「種類:テーブル」を控える
     *
     * @param  array<string, array<string, true>>  $outside
     */
    private function collectOutside(array &$outside, string $connection, string $kind, string $table): void
    {
        if (in_array($connection, $this->auditAllowedConnections ?? [], true)) {
            return;
        }

        $outside[$connection]["{$kind}:{$table}"] = true;
    }

    /**
     * 許可外の書き込みがあれば Log::warning を 1 回出す（例外にしない。書き込みも止めない）
     *
     * @param  array<string, array<string, true>>  $outside
     */
    private function warnOutside(array $outside): void
    {
        if ($outside === []) {
            return;
        }

        $writes = [];
        foreach ($outside as $connection => $targets) {
            $writes[$connection] = array_keys($targets);
        }

        // narrow: 警告ではなく、呼び出し側の処理（例外 or BEGIN を足して続行）に任せる
        if ($this->auditOnOutside !== null) {
            ($this->auditOnOutside)($writes);

            // 例外にならずに戻った接続は、BEGIN が足された前提で対象に加える（次の書き込みで再び呼ばない）
            foreach (array_keys($writes) as $connection) {
                $this->allowWriteScopeConnection($connection);
            }

            return;
        }

        \Log::warning('write_transaction_scope(detect): 絞っていたら BEGIN の対象外になる接続へ書き込みます', [
            'use_case' => $this->auditUseCase,
            'allowed_connections' => $this->auditAllowedConnections,
            'outside_writes' => $writes,
        ]);
    }

    /**
     * ログRepository以外をクリア
     *
     * @return void
     */
    private function clearExceptLogs(): void
    {
        // 各Repositoryのキューをクリア（ログ以外）
        foreach ($this->repositories as $repository) {
            if (! ($repository instanceof _BaseLogRepository)) {
                $repository->clearQueue();
            }
        }

        // リポジトリリストからログ以外を削除
        $this->repositories = array_filter(
            $this->repositories,
            fn ($repository) => $repository instanceof _BaseLogRepository
        );
    }

    /**
     * 登録されたすべてのリポジトリの操作をバッチ実行
     * execAllQuery()のエイリアス
     *
     * @return void
     *
     * @throws \Exception
     */
    public function flush(): void
    {
        $this->execAllQuery();
    }

    /**
     * 未実行の書き込みがキューに積まれているか
     *
     * flush() で実際にINSERT / UPDATE / DELETE / ログINSERTになるものだけを数える。
     * Repository は読み取りのメモリキャッシュにも setModel() を使うため、
     * 変更の無い既存モデル（exists かつ dirty なし）がキューにあるだけでは書き込みとみなさない
     * （OperationCollector が UPDATE を作らないものと同じ基準）。
     * 登録済みのままキューが空のRepository（flush後のログRepositoryなど）も数えない。
     *
     * 検知できるのは QueryManager に積む書き込みだけ。DB::table() の直接書き込み・Eloquent の直接保存・
     * Redis/Cache への書き込み・ジョブ/イベントの発行は検知しない。
     */
    public function hasPendingWrites(): bool
    {
        foreach ([...array_values($this->repositories), ...array_values($this->purchaseLogRepositories)] as $repository) {
            if ($repository->getQueuedDeleteModels() !== []) {
                return true;
            }

            $isLog = $repository instanceof _BaseLogRepository;

            foreach ($repository->getQueuedModels() as $model) {
                // ログは追記のみなので、積まれていれば書き込み。それ以外は新規か変更ありのときだけ
                if ($isLog || ! $model->exists || $model->isDirty()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 全てのRepositoryとモデルをクリア
     *
     * @return void
     */
    public function clear(): void
    {
        // 各Repositoryのキューをクリア
        foreach ($this->repositories as $repository) {
            $repository->clearQueue();
        }

        foreach ($this->purchaseLogRepositories as $repository) {
            $repository->clearQueue();
        }

        $this->repositories = [];
        $this->purchaseLogRepositories = [];
        $this->updatedResources = new UpdatedResources;
    }
}
