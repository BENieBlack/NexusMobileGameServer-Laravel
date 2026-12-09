<?php

namespace Nexus\Core\UnitOfWork\Contracts;

use Nexus\Core\Repositories\_BaseRepositoryInterface;
use Nexus\Core\UnitOfWork\UpdatedResources;

/**
 * QueryManagerInterface
 *
 * Unit of Workパターンを実装するQueryManagerのインターフェース
 * リポジトリからの操作を収集し、バッチで実行する
 */
interface QueryManagerInterface
{
    /**
     * リポジトリを登録
     *
     * @param  _BaseRepositoryInterface  $repository
     * @param  bool  $isPurchaseLog  課金ログかどうか（ログリポジトリの場合のみ使用）
     * @return void
     */
    public function registerRepository(_BaseRepositoryInterface $repository, bool $isPurchaseLog = false): void;

    /**
     * 登録されたすべてのリポジトリの操作をバッチ実行
     *
     * @return void
     */
    public function flush(): void;

    /**
     * ログのみをトランザクション外で実行
     *
     * @return void
     */
    public function execAllLogs(): void;

    /**
     * ここまでに INSERT / UPDATE した trx のモデルを取り出す（取り出すと空に戻る）
     *
     * コミット後に呼ぶ。クライアントに、何が変わったかを返すために使う。
     */
    public function pullUpdatedResources(): UpdatedResources;

    /**
     * 控えた更新を捨てる（ロールバックしたとき）
     */
    public function discardUpdatedResources(): void;

    /**
     * まだ実行していない書き込み（INSERT / UPDATE / DELETE / ログ）がキューに積まれているか
     *
     * 読み取り専用の入口が、書き込みの混入（誤用）を検知するために使う。
     */
    public function hasPendingWrites(): bool;

    /**
     * すべてのリポジトリをクリア
     *
     * @return void
     */
    public function clear(): void;

    /**
     * 書き込み先の接続の監査（書き込みトランザクションの絞り込み設計の `detect`）を設定する
     *
     * 設定すると、flush() / execAllLogs() が DML を出す前に、書き込み先の接続を $allowedConnections と突き合わせ、
     * 含まれない接続への書き込みを Log::warning で記録する（記録するだけで、書き込みも例外も変えない）。
     * null を渡すと監査をやめる（既定。何もしない）。
     *
     * @param  array<int, string>|null  $allowedConnections  「絞った場合の BEGIN の対象」の接続名
     * @param  string  $useCase  警告に載せる UseCase のクラス名
     * @param  \Closure|null  $onOutside  narrow 用。null でなければ、警告の代わりに DML の前に
     *                                    `$onOutside(array<string, array<int, string>> $writes)`（接続名 → 「種類:テーブル」の一覧）を呼ぶ。
     *                                    例外を投げれば書き込みは止まる。戻れば、その接続を対象に加えて続行する。
     *                                    この場合、突き合わせの失敗も握らず伝える
     * @return array{allowed: array<int, string>|null, use_case: string, on_outside: \Closure|null} 設定する前の状態（入れ子・再入のとき、終わりに戻すため）
     */
    public function setWriteScopeAudit(?array $allowedConnections, string $useCase = '', ?\Closure $onOutside = null): array;

    /**
     * 監査の対象に接続を加える（監査していないときは何もしない）
     *
     * BEGIN を後から足した接続（sign_up の割り当て直後など）を、対象外として扱わないために使う。
     */
    public function allowWriteScopeConnection(string $connection): void;

    /**
     * flush() / execAllLogs() / execPurchaseQuery() が DML を出している最中か
     *
     * 直接書き込みの検査（DB::listen）が、QueryManager 経由の書き込みを二重に数えないために使う。
     * QueryManager 経由の書き込みの接続は、上の write scope の監査が DML の前に見ている。
     */
    public function isExecutingBatch(): bool;
}
