<?php

namespace Nexus\Core\Repositories\Master;

use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nexus\Core\Models\Master\_BaseMst;
use Nexus\Core\Repositories\_BaseRepository;
use Nexus\Core\Support\CustomCollection;
use Nexus\Core\Tracing\SpanProbe;
use Throwable;

/**
 * _BaseMstRepository
 *
 * マスターデータのRepository基底クラス
 * キャッシュ機能を含む読み取り専用操作を提供
 *
 * @template T of _BaseMst
 *
 * @extends _BaseRepository<int|string, T>
 *
 * @implements _BaseMstRepositoryInterface<T>
 */
abstract class _BaseMstRepository extends _BaseRepository implements _BaseMstRepositoryInterface
{
    /**
     * キャッシュキーのプレフィックス
     *
     * キー形式は `mst:{DB名}:{テーブル名}:all`（DB名 = その版の mst DB。設計: docs/design/master-distribution/db.md 8.4）。
     * 版の DB は作成後に書き換えないので、このキーの中身は永久に正しく、破棄は要らない（版が変われば別のキーを引く）。
     * 組み立ては buildCacheKey()。運営ツールの MasterCacheInvalidator と同じ文字列を持つ契約は MasterCacheKeyContractTest（api / tool）が固定している。変えるときは両方。
     */
    protected string $cachePrefix = 'mst';

    /**
     * キャッシュドライバー名（Redis キャッシュを使用）
     */
    protected string $cacheDriver = 'redis';

    /**
     * データベース接続名
     */
    protected string $connection = 'master';

    /**
     * キャッシュミス時のロック（スタンピード対策）。ロックの有効期限（秒）。読み込みが長引いても自然に消える長さ
     */
    private const STAMPEDE_LOCK_SECONDS = 10;

    /**
     * ロックを待つ上限（ミリ秒）。超えたら待たずに DB から直接読む
     * 待機上限を超える重い読み込みでは、待っていた全員が DB 直読みに落ちる（スタンピード抑止より可用性を優先する設計）
     */
    private const STAMPEDE_LOCK_WAIT_MS = 300;

    /**
     * ロック取得を再試行する間隔（ミリ秒）
     */
    private const STAMPEDE_LOCK_POLL_MS = 25;

    /**
     * データベースまたはメモリからデータを取得
     * キャッシュ（Redis）から取得、存在しない場合はDBから取得してキャッシュに保存
     *
     * @return CustomCollection<int|string, T>
     */
    public function queryOrMemory(): CustomCollection
    {
        if ($this->models !== null) {
            return $this->models;
        }

        // 区間の計測（開発用。メモリにあるときは計らない）
        $leave = SpanProbe::enter('repository', static::class, 'queryOrMemory');

        try {
            $modelInstance = new $this->modelClass;
            $tableName = $modelInstance->getTable();
            $cacheKey = $this->buildCacheKey($tableName);

            // Laravel Cacheを使ってキャッシュから取得、なければDBから取得してキャッシュに保存
            $cached = $this->rememberOrLoad($cacheKey);

            // CustomCollectionとして保存
            /** @var CustomCollection<int|string, T> $models */
            $models = new CustomCollection($cached);
            $this->models = $models;

            return $this->models;
        } finally {
            SpanProbe::leave($leave);
        }
    }

    /**
     * Redis のキャッシュから取得する。キャッシュが使えないとき（Redis 障害）は DB から直接読む
     *
     * 読み込みのクロージャ自身の例外（DB 障害など）は握りつぶさずそのまま投げる。
     *
     * @return array<int|string, T>
     */
    private function rememberOrLoad(string $cacheKey): array
    {
        $state = new \stdClass;
        $state->built = null;
        $state->loaderFailed = false;

        try {
            // store の取得で例外になったときも、下の catch で DB 直読みに落とす
            $store = Cache::store($this->cacheDriver);

            // キャッシュミスのときだけ呼ばれる。同じキーを多数のリクエストが同時に DB へ読みに行かないよう、ロックで 1 本に絞る
            $load = function () use ($state, $store, $cacheKey): array {
                $lock = $this->acquireStampedeLock($store, $cacheKey);

                try {
                    // ロックを待つあいだに、先に読んだリクエストが保存していればそれを使う
                    $filled = $this->peekCache($store, $cacheKey);

                    if ($filled !== null) {
                        return $filled;
                    }

                    $built = $state->built = $this->loadKeyedRecords();

                    // ロックを手放す前に保存する。後に回すと、待機側がその隙間でロックを取って「まだ無い」と判じ、DB を再読みする
                    $this->putCache($store, $cacheKey, $built);

                    return $built;
                } catch (Throwable $e) {
                    $state->loaderFailed = true;

                    throw $e;
                } finally {
                    $this->releaseStampedeLock($lock);
                }
            };

            return $store->remember($cacheKey, $this->cacheTtl, $load);
        } catch (Throwable $e) {
            if ($state->loaderFailed) {
                throw $e;
            }

            Log::warning('マスターキャッシュが使えないため DB から直接読みます', [
                'cache_key' => $cacheKey,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            // 読み込み済み（保存だけ失敗）ならそれを使う
            return $state->built ?? $this->loadKeyedRecords();
        }
    }

    /**
     * スタンピード対策のロックを取る。取れない・待ち切れない・ロックの仕組みが使えないときは null
     *
     * null のときは呼び出し側が従来どおり DB から直接読む（ロックのせいで可用性を落とさない）。
     * 待つのは STAMPEDE_LOCK_WAIT_MS までの短い間だけ。
     *
     * @param  mixed  $store  Cache::store() の戻り値
     */
    private function acquireStampedeLock(mixed $store, string $cacheKey): mixed
    {
        try {
            $lock = $store->lock("lock:{$cacheKey}", self::STAMPEDE_LOCK_SECONDS);
            $deadline = microtime(true) + self::STAMPEDE_LOCK_WAIT_MS / 1000;

            do {
                if ($lock->get()) {
                    return $lock;
                }

                usleep(self::STAMPEDE_LOCK_POLL_MS * 1000);
            } while (microtime(true) < $deadline);
        } catch (Throwable) {
            // ロックが使えない（Redis 障害など）。握りつぶして直接読みに進む
        }

        return null;
    }

    /**
     * ロックを手放す。失敗しても TTL で消えるので握りつぶす
     */
    private function releaseStampedeLock(mixed $lock): void
    {
        if ($lock === null) {
            return;
        }

        try {
            $lock->release();
        } catch (Throwable) {
            // 有効期限（STAMPEDE_LOCK_SECONDS）で自然に消える
        }
    }

    /**
     * 読み込んだ全件をキャッシュに保存する。失敗しても結果は呼び出し側が返すので握りつぶす
     *
     * @param  mixed  $store  Cache::store() の戻り値
     * @param  array<int|string, T>  $built
     */
    private function putCache(mixed $store, string $cacheKey, array $built): void
    {
        try {
            $store->put($cacheKey, $built, $this->cacheTtl);
        } catch (Throwable) {
            // 保存だけ失敗。DB の値は返す（次のリクエストが読み直す）
        }
    }

    /**
     * キャッシュに既にある全件を取る。無い・読めないときは null
     *
     * @param  mixed  $store  Cache::store() の戻り値
     * @return array<int|string, T>|null
     */
    private function peekCache(mixed $store, string $cacheKey): ?array
    {
        try {
            $value = $store->get($cacheKey);
        } catch (Throwable) {
            return null;
        }

        /** @var array<int|string, T>|null $result */
        $result = is_array($value) ? $value : null;

        return $result;
    }

    /**
     * 全行をユニークキーの連結をキーにして読む
     *
     * @return array<int|string, T>
     */
    private function loadKeyedRecords(): array
    {
        // ユニークキーの連結をキーにする。
        // 'id' 決め打ちにすると、複合主キーで id 列を持たない
        // マスター（mst_vip_level_reward など）が
        // 全行同じキーに潰れて1件しか読めなくなる
        $uniqueKeys = $this->getUniqueKeys();
        $keyed = [];

        foreach ($this->modelClass::all() as $record) {
            $key = [];

            foreach ($uniqueKeys as $uniqueKey) {
                $key[] = $record->{$uniqueKey};
            }

            $keyed[implode(':', $key)] = $record;
        }

        return $keyed;
    }

    /**
     * IDでマスターレコードを取得
     * メモリキャッシュから取得
     *
     * @param  int|string  $mstRecordId
     * @return T|null
     */
    public function selectById($mstRecordId)
    {
        // 全データをメモリキャッシュにロード
        $this->queryOrMemory();

        // メモリキャッシュから取得
        return $this->findCachedModel($mstRecordId);
    }

    /**
     * 複数のIDでマスターレコードを取得
     * メモリキャッシュから取得
     *
     * @param  array<int|string>  $ids
     * @return CustomCollection<int, T> values()でキーを詰め直すため0始まりのint
     */
    public function selectListByIds(array $ids): CustomCollection
    {
        // 全データをメモリキャッシュにロード
        $this->queryOrMemory();

        // メモリキャッシュから複数取得
        return (new CustomCollection($ids))
            ->map(fn ($id) => $this->findCachedModel($id))
            ->filter() // null を除外
            ->values(); // キーをリセット
    }

    /**
     * setModel は Master では使用しない（読み取り専用）
     *
     * @param  mixed  $model
     *
     * @throws \BadMethodCallException
     */
    public function setModel($model): void
    {
        throw new \BadMethodCallException('setModel() is not supported in MstRepository. MstRepository is read-only.');
    }

    /**
     * setModels は Master では使用しない（読み取り専用）
     *
     * @param  CustomCollection<int|string, mixed>  $models
     *
     * @throws \BadMethodCallException
     */
    protected function setModels(CustomCollection $models): void
    {
        throw new \BadMethodCallException('setModels() is not supported in MstRepository. MstRepository is read-only.');
    }

    /**
     * キャッシュをクリアする（テスト用）
     * Redisキャッシュとメモリキャッシュの両方をクリアする
     */
    public function clearCache(): void
    {
        // メモリキャッシュをクリア
        $this->models = null;

        // Redisキャッシュをクリア
        $modelInstance = new $this->modelClass;
        $tableName = $modelInstance->getTable();
        $cacheKey = $this->buildCacheKey($tableName);

        Cache::store($this->cacheDriver)->forget($cacheKey);
    }

    /**
     * 全件キャッシュの Redis キーを組み立てる（`mst:{DB名}:{テーブル名}:all`）
     *
     * DB名は、いま実際に繋がっている mst の database（getDatabaseName）から取る。
     * 版の解決の仕組みに依存せず、読む先の DB とキーが必ず一致する。
     * getDatabaseName() は設定値を返すだけで、接続は開かない。
     */
    protected function buildCacheKey(string $tableName): string
    {
        $databaseName = DB::connection($this->connection)->getDatabaseName();

        return "{$this->cachePrefix}:{$databaseName}:{$tableName}:all";
    }

    /**
     * 全てのMasterリポジトリのキャッシュをクリアする（テスト用静的メソッド）
     */
    public static function clearAllCaches(): void
    {
        // Redisキャッシュ全体をクリア（テスト環境のみで使用）
        /** @var RedisStore $store */
        $store = Cache::store('redis');
        $store->flush();
    }
}
