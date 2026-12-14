<?php

namespace Nexus\Core\Repositories\Master;

use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Models\Master\_BaseMst;
use Nexus\Core\Repositories\_BaseRepository;
use Nexus\Core\Support\CustomCollection;
use Nexus\Core\Support\StampedeLockedCache;
use Nexus\Core\Tracing\SpanProbe;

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
     * ミス時はキーごとのロックで DB 読みを 1 本に絞る（StampedeLockedCache）。
     * 読み込みのクロージャ自身の例外（DB 障害など）は握りつぶさずそのまま投げる。
     *
     * @return array<int|string, T>
     */
    private function rememberOrLoad(string $cacheKey): array
    {
        /** @var array<int|string, T> $result */
        $result = StampedeLockedCache::remember(
            $this->cacheDriver,
            $cacheKey,
            $this->cacheTtl,
            fn (): array => $this->loadKeyedRecords(),
            true
        );

        return $result;
    }

    /**
     * 全行をユニークキーの連結をキーにして読む
     *
     * 読み込みの中身は loadAllRecords() に任せる。l10n を JOIN して読む Repository は
     * loadAllRecords() を上書きする（キーの組み立てはここで共通にする）。
     *
     * @return array<int|string, T>
     */
    protected function loadKeyedRecords(): array
    {
        // ユニークキーの連結をキーにする。
        // 'id' 決め打ちにすると、複合主キーで id 列を持たない
        // マスター（mst_vip_level_reward など）が
        // 全行同じキーに潰れて1件しか読めなくなる
        $uniqueKeys = $this->getUniqueKeys();
        $keyed = [];

        foreach ($this->loadAllRecords() as $record) {
            $key = [];

            foreach ($uniqueKeys as $uniqueKey) {
                $key[] = $record->{$uniqueKey};
            }

            $keyed[implode(':', $key)] = $record;
        }

        return $keyed;
    }

    /**
     * キャッシュに置く全行を DB から読む
     *
     * 既定は親テーブル 1 つの全行。親テーブルと `__l10n` を JOIN して読むなど、
     * 読み方を変えたい子が上書きする（キャッシュのキーを変えるなら buildCacheKey() と
     * cacheKeysToClear() も上書きする）。
     *
     * @return iterable<T>
     */
    protected function loadAllRecords(): iterable
    {
        return $this->modelClass::all();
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

        // Redisキャッシュをクリア（キーが複数ある Repository は cacheKeysToClear() が全部返す）
        $modelInstance = new $this->modelClass;
        $tableName = $modelInstance->getTable();

        foreach ($this->cacheKeysToClear($tableName) as $cacheKey) {
            Cache::store($this->cacheDriver)->forget($cacheKey);
        }
    }

    /**
     * clearCache() が消す Redis キーの一覧
     *
     * 既定は buildCacheKey() の 1 本。言語ごとにキーを持つ Repository などが上書きする。
     *
     * @return list<string>
     */
    protected function cacheKeysToClear(string $tableName): array
    {
        return [$this->buildCacheKey($tableName)];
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
