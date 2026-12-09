<?php

namespace App\Persistence;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Nexus\Core\UnitOfWork\Contracts\QueryManagerInterface;
use Throwable;
use WeakReference;

/**
 * DirectWriteGuard
 *
 * `executeWithTransaction()` の最中に、QueryManager を通らない直接書き込み（`DB::table()->insert()`・
 * Eloquent の `increment()` / `Model::insert()` など）が、BEGIN の対象外の接続へ出たことを、SQL 実行後に見つける検査
 * （`detect` / `narrow` の拡張。設計: docs/design/write-transaction-shard-narrowing.md の 7.3）。
 *
 * 仕組み:
 * - `QueryExecuted`（`DB::listen` と同じイベント）のリスナーを、最初の enter() で 1 回だけ登録する。
 *   Laravel のイベント・ディスパッチャはリスナーの個別解除ができないので、「解除」はリスナーを外すことではなく、
 *   enter() が積んだ枠（frame）を leave() で外すこと。枠が 0 のとき、リスナーは先頭で戻るだけで何もしない。
 * - 枠は UseCase の executeWithTransaction() ごとに積む（入れ子・再入は積み重ね、いちばん内側の枠で判定する）。
 *   枠を持つのは `transaction_scope` が `detect` / `narrow` のときだけ。`all` は enter() を呼ばないので何も起きない。
 * - 判定: 書き込み SQL（先頭の動詞が INSERT / UPDATE / DELETE / REPLACE）が、system・shard の接続のうち、
 *   枠の「BEGIN した接続の集合」に無い接続へ出たら違反。master・adm など BEGIN の対象に入らない接続は見ない。
 * - 二重に数えない: QueryManager 経由の書き込みは、既に QueryManager の監査が DML の前に見ている。
 *   QueryManager が DML を出している間（isExecutingBatch()）は判定しない。
 * - 除外: COMMIT のコールバック（afterCommit の sync ジョブなど）の間は suspended() で判定を止める。
 *   `executeReadOnly()` は枠を積まない（書き込みが出ること自体は別の検査の対象）。
 *   `executeWithTransaction()` の外（ジョブ・コマンド）にも枠は無いので対象外。
 *
 * 限界（SQL 実行後の検出）:
 * - `QueryExecuted` は SQL を実行した後に発火する。BEGIN していない接続への書き込みは自動コミットで確定済みで、
 *   非本番で LogicException にしても、その書き込み自体は戻らない（BEGIN 済みの接続の ROLLBACK だけが行われる）。
 *   QueryManager の検査（DML の前に止める）より弱い。
 * - 本番は Log::error で収集するだけ（後追い BEGIN はしない。SQL は既に実行済みで、遅い）。
 * - リクエスト外（ジョブ・コマンド）は対象外。テストは外側の DatabaseTransactions が全接続をラップするため、
 *   `transactionLevel()` では判定せず、UseCase が BEGIN した接続の集合との突き合わせで判定する。
 * - ログには SQL 本文・バインド値を出さない（個人情報・秘密を避ける）。接続名・種類・テーブル名だけ。
 */
class DirectWriteGuard
{
    /**
     * リスナーを登録済みのイベント・ディスパッチャ（アプリごとに 1 回だけ登録するための目印）
     *
     * @var WeakReference<object>|null
     */
    private static ?WeakReference $registeredOn = null;

    /**
     * 積んだ枠（いちばん後ろが内側）
     *
     * - use_case: ログに載せる UseCase のクラス名
     * - begun: BEGIN した接続の集合を返す（後追い BEGIN を反映するため、呼ぶたびに読む）
     * - enforce: true なら narrow（非本番は例外・本番は Log::error）、false なら detect（Log::warning だけ）
     * - reported: ログを出した「接続・種類・テーブル」（同じ書き込みの繰り返しで、ログを増やさない）
     *
     * @var array<int, array{use_case: string, begun: Closure, enforce: bool, reported: array<string, true>}>
     */
    private array $frames = [];

    /**
     * 判定を止めている深さ（0 なら止めていない）
     */
    private int $suspended = 0;

    /**
     * リスナーの中（ログ出力などで再び SQL が出ても再入しない）
     */
    private bool $handling = false;

    /**
     * 直前に処理した SQL イベント（同じイベントを 2 回処理しないための目印）
     *
     * Event::fake() のようにコンテナの events を差し替えるテストでは、実ディスパッチャに同じリスナーが 2 個付きうる。
     * 同じ QueryExecuted が 2 回届いても、報告・ログが二重にならないようにする。
     *
     * @var WeakReference<QueryExecuted>|null
     */
    private ?WeakReference $lastEvent = null;

    /**
     * 検査を始める（executeWithTransaction() の BEGIN の後に呼び、finally で leave() する）
     *
     * @param  Closure  $begun  BEGIN した接続名の集合を返す（narrow: 後追い BEGIN を含む実際の集合。detect: 絞った場合の集合）
     * @param  bool  $enforce  narrow なら true、detect なら false
     */
    public function enter(string $useCase, Closure $begun, bool $enforce): void
    {
        $this->registerListener();

        $this->frames[] = ['use_case' => $useCase, 'begun' => $begun, 'enforce' => $enforce, 'reported' => []];
    }

    /**
     * 検査を終える（enter() の対。入れ子・再入でも、外側の枠に戻る）
     */
    public function leave(): void
    {
        array_pop($this->frames);
    }

    /**
     * 検査中の枠があるか（テスト・確認用）
     */
    public function isActive(): bool
    {
        return $this->frames !== [];
    }

    /**
     * 処理の間だけ判定を止める（COMMIT のコールバックで走る afterCommit の sync ジョブの書き込みを除くため）
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function suspended(callable $callback): mixed
    {
        $this->suspended++;

        try {
            return $callback();
        } finally {
            $this->suspended--;
        }
    }

    /**
     * 実行済みの SQL を判定する
     *
     * @throws LogicException narrow の非本番で、BEGIN の対象外の接続への書き込みだったとき
     */
    public function handle(QueryExecuted $event): void
    {
        // 枠が無い（executeWithTransaction() の外・all）・止めている・自分のログ出力の中なら、何もしない
        if ($this->frames === [] || $this->suspended > 0 || $this->handling) {
            return;
        }

        // 同じイベントの二重処理を防ぐ（リスナーが重複登録されても 1 回だけ判定する）
        if ($this->lastEvent?->get() === $event) {
            return;
        }
        $this->lastEvent = WeakReference::create($event);

        $violation = null;

        $this->handling = true;
        try {
            $violation = $this->detect($event);
        } catch (Throwable $e) {
            // 判定の失敗（SQL の解析・設定の読み出しなど）で業務を止めない。握ったことだけ残す
            $this->logSafely('warning', 'write_transaction_scope: 直接書き込みの検査に失敗しました', ['error' => $e->getMessage()]);
        } finally {
            $this->handling = false;
        }

        if ($violation === null) {
            return;
        }

        $this->report($violation);
    }

    /**
     * 違反かどうかを返す（違反でなければ null）
     *
     * @return array{connection: string, kind: string, table: string|null, begun: array<int, string>}|null
     */
    private function detect(QueryExecuted $event): ?array
    {
        // pretend（SQL を実行しないで出すだけ）は書き込みではない
        if ($event->connection->pretending()) {
            return null;
        }

        $write = self::parseWrite($event->sql);
        if ($write === null) {
            return null;
        }

        $connection = $event->connectionName;

        // BEGIN の対象になりうる接続（system・shard）だけ見る。master・adm などは対象外
        if (! in_array($connection, self::transactionalConnections(), true)) {
            return null;
        }

        $frame = $this->frames[count($this->frames) - 1];
        $begun = ($frame['begun'])();
        if (in_array($connection, $begun, true)) {
            return null;
        }

        // QueryManager 経由（flush / execAllLogs）の書き込みは、QueryManager の監査が見ているので数えない
        if (app(QueryManagerInterface::class)->isExecutingBatch()) {
            return null;
        }

        return ['connection' => $connection, 'kind' => $write['kind'], 'table' => $write['table'], 'begun' => array_values($begun)];
    }

    /**
     * 違反を報告する
     *
     * - detect: Log::warning（例外にしない）
     * - narrow 非本番: LogicException（SQL は実行済み。BEGIN 済みの接続は呼び出し側の catch が ROLLBACK する）
     * - narrow 本番: Log::error（収集のみ。業務は続ける。後追い BEGIN はしない = SQL は既に実行済みのため）
     *
     * @param  array{connection: string, kind: string, table: string|null, begun: array<int, string>}  $violation
     *
     * @throws LogicException
     */
    private function report(array $violation): void
    {
        $index = count($this->frames) - 1;
        $frame = $this->frames[$index];
        $context = [
            'use_case' => $frame['use_case'],
            'connection' => $violation['connection'],
            'kind' => $violation['kind'],
            'table' => $violation['table'],
            'begun_connections' => $violation['begun'],
        ];

        if (! $frame['enforce']) {
            if ($this->markReported($index, $violation)) {
                $this->logSafely('warning', 'write_transaction_scope(detect): 絞っていたら BEGIN の対象外になる接続へ、QueryManager を通らない直接書き込みがありました', $context);
            }

            return;
        }

        if (! app()->isProduction()) {
            throw new LogicException(
                $frame['use_case'].' は executeWithTransaction() の BEGIN の対象外の接続（'.$violation['connection'].'）へ、'
                .'QueryManager を通らない直接書き込み（'.$violation['kind'].':'.($violation['table'] ?? '?').'）をしました。'
                .'SQL は実行済みで、この接続の書き込みは自動コミットで確定している可能性があります（BEGIN 済みの接続だけ ROLLBACK します）。'
                .'Repository 経由（QueryManager）にするか、他の shard へ書く必要があるなら設計変更として #[TransactionConnections] で宣言してください。'
            );
        }

        if ($this->markReported($index, $violation)) {
            $this->logSafely('error', 'write_transaction_scope(narrow): BEGIN の対象外の接続へ、QueryManager を通らない直接書き込みがありました（実行後の検出。後追い BEGIN はしません）', $context);
        }
    }

    /**
     * 同じ「接続・種類・テーブル」を初めて報告するなら true（枠ごとに 1 回だけログを出す）
     *
     * @param  array{connection: string, kind: string, table: string|null, begun: array<int, string>}  $violation
     */
    private function markReported(int $index, array $violation): bool
    {
        $key = $violation['connection'].'|'.$violation['kind'].'|'.($violation['table'] ?? '');

        if (isset($this->frames[$index]['reported'][$key])) {
            return false;
        }

        $this->frames[$index]['reported'][$key] = true;

        return true;
    }

    /**
     * ログの書き込みに失敗しても、業務を止めない
     *
     * @param  array<string, mixed>  $context
     */
    private function logSafely(string $level, string $message, array $context): void
    {
        $this->handling = true;

        try {
            Log::$level($message, $context);
        } catch (Throwable) { // @phpstan-ignore catch.neverThrown (ログチャンネルの書き込み失敗は実行時に起きうる)
            // ログの書き込みに失敗しても、業務は止めない
        } finally {
            $this->handling = false;
        }
    }

    /**
     * リスナーを登録する（同じ実ディスパッチャには 1 回だけ。テストでアプリが作り直されたら、また登録する）
     */
    private function registerListener(): void
    {
        // コンテナの events ではなく、DB 接続が実際にイベントを流すディスパッチャを基準にする。
        // Event::fake() が events を差し替えても、実ディスパッチャに同じリスナーが 2 個付かない
        $dispatcher = DB::connection('system')->getEventDispatcher() ?? app('events');

        if (self::$registeredOn?->get() === $dispatcher) {
            return;
        }

        self::$registeredOn = WeakReference::create($dispatcher);

        // 状態はコンテナの（scoped の）インスタンスが持つ。リスナーは呼ばれるたびに取り直し、古いインスタンスを抱えない
        $dispatcher->listen(QueryExecuted::class, static function (QueryExecuted $event): void {
            app(self::class)->handle($event);
        });
    }

    /**
     * BEGIN の対象になりうる接続（system と各 shard。PITR ログの接続は shard と同名）
     *
     * @return array<int, string>
     */
    private static function transactionalConnections(): array
    {
        /** @var array<int, string> $shards */
        $shards = config('database.pitr.active_shard_connections', []);

        return ['system', ...$shards];
    }

    /**
     * SQL が書き込み（INSERT / UPDATE / DELETE / REPLACE）なら、種類とテーブル名を返す（それ以外は null）
     *
     * 先頭の動詞で判定する（SELECT・SAVEPOINT・START TRANSACTION・COMMIT などは null）。
     * 種類は insert / update / delete（REPLACE は insert）。テーブルは SQL から取れたときだけ（スキーマ名・引用符は外す）。
     *
     * @return array{kind: string, table: string|null}|null
     */
    public static function parseWrite(string $sql): ?array
    {
        $head = ltrim($sql, " \t\n\r\0\x0B(");

        // 先頭のコメント（/* ... */）を読み飛ばす
        while (str_starts_with($head, '/*')) {
            $end = strpos($head, '*/');
            if ($end === false) {
                return null;
            }
            $head = ltrim(substr($head, $end + 2), " \t\n\r\0\x0B(");
        }

        if (preg_match('/^(insert|replace|update|delete)\b/i', $head, $verb) !== 1) {
            return null;
        }

        $name = '((?:[`"\w]+\.)?[`"\w]+)';
        $kind = strtolower($verb[1]);
        $pattern = match ($kind) {
            'insert' => '/^insert\s+(?:(?:low_priority|delayed|high_priority|ignore)\s+)*(?:into\s+)?'.$name.'/i',
            'replace' => '/^replace\s+(?:(?:low_priority|delayed)\s+)*(?:into\s+)?'.$name.'/i',
            'update' => '/^update\s+(?:(?:low_priority|ignore)\s+)*'.$name.'/i',
            default => '/^delete\s+(?:(?:low_priority|quick|ignore)\s+)*from\s+'.$name.'/i',
        };

        $table = null;
        if (preg_match($pattern, $head, $matches) === 1) {
            $parts = explode('.', $matches[1]);
            $table = trim(end($parts), '`"');
        }

        return ['kind' => $kind === 'replace' ? 'insert' : $kind, 'table' => $table];
    }
}
