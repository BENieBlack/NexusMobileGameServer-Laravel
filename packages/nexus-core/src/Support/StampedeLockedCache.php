<?php

namespace Nexus\Core\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * StampedeLockedCache
 *
 * キャッシュミス時に、キーごとのロックで DB 読みを 1 本に絞る（スタンピード対策）。
 * Cache::remember の置き換えとして使う。マスター（_BaseMstRepository）と sys の Repository が共有する。
 *
 * - ロックを取れない・待ち切れない・ロックの仕組みが使えないときは、ロックなしで読み込む（可用性を優先する）
 * - ロックを取れたら、もう一度 get で再確認し、保存済みなら読み込まない
 * - 読み込み直後に保存してからロックを手放す（後に回すと、待機側がその隙間で再読みする）
 * - 読み込みのクロージャ自身の例外は握らず、ロックを手放して伝える
 * - 最初の get でヒットしたら、ロックもローダも使わず、保存し直さない（TTL を延ばさない）
 * - ローダが null を返したら保存せず直ちにロックを手放す（保存されないのでロックの効果はない）
 */
final class StampedeLockedCache
{
    /**
     * ロックの有効期限（秒）。読み込みが長引いても自然に消える長さ
     */
    public const LOCK_SECONDS = 10;

    /**
     * ロックを待つ上限（ミリ秒）。超えたら待たずに読み込む
     * 待機上限を超える重い読み込みでは、待っていた全員が直読みに落ちる（スタンピード抑止より可用性を優先する設計）
     */
    public const LOCK_WAIT_MS = 300;

    /**
     * ロック取得を再試行する間隔（ミリ秒）
     */
    public const LOCK_POLL_MS = 25;

    /**
     * キャッシュから取る。無ければロックを取って $loader で読み込み、保存して返す
     *
     * 流れ: get（ヒットならそのまま返す。ロックもローダも使わず、再保存もしない）
     * → ミスならロック取得 → ロック内で再確認の get → ローダ → put → 解放。
     *
     * `null` を返すローダは保存されない（Laravel の put は null を forget にする）ので、ロックの効果はない。
     * 待たせないよう、ロックを取ってローダを走らせた直後（保存せず）すぐに解放する。
     * `null` が通常の結果になる読み込みには使わず、従来の Cache::remember を使うこと。
     *
     * @template T
     *
     * @param  Closure(): T  $loader  キャッシュミスのときだけ呼ぶ。この例外は握らない
     * @param  bool  $degradeOnStoreFailure  true のとき、store の取得・読み書きの例外（Redis 障害）を握って $loader で直接読む。
     *                                       false のときは従来の Cache::remember と同じく、その例外を伝える（ロックの例外は常に握る）
     * @return T
     */
    public static function remember(string $driver, string $cacheKey, int $ttl, Closure $loader, bool $degradeOnStoreFailure = false): mixed
    {
        try {
            // store の取得で例外になったときも、下の catch で直読みに落とす
            $store = Cache::store($driver);
            $cached = $store->get($cacheKey);
        } catch (Throwable $e) {
            if (! $degradeOnStoreFailure) {
                throw $e;
            }

            Log::warning('キャッシュが使えないため DB から直接読みます', [
                'cache_key' => $cacheKey,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return $loader();
        }

        if ($cached !== null) {
            return $cached;
        }

        $lock = self::acquireLock($store, $cacheKey);

        try {
            // ロックを待つあいだに、先に読んだリクエストが保存していればそれを使う（保存し直さない）
            $filled = self::peek($store, $cacheKey, $degradeOnStoreFailure);

            if ($filled !== null) {
                return $filled;
            }

            $built = $loader();

            if ($built === null) {
                // 保存されない結果なので、待機側を待たせないよう直ちに手放す
                self::releaseLock($lock);
                $lock = null;

                /** @var T $nullResult */
                $nullResult = null;

                return $nullResult;
            }

            // ロックを手放す前に保存する（後に回すと、待機側がその隙間で再読みする）
            self::put($store, $cacheKey, $built, $ttl, $degradeOnStoreFailure);

            return $built;
        } finally {
            self::releaseLock($lock);
        }
    }

    /**
     * ロックを取る。取れない・待ち切れない・ロックの仕組みが使えないときは null
     */
    private static function acquireLock(mixed $store, string $cacheKey): mixed
    {
        try {
            $lock = $store->lock("lock:{$cacheKey}", self::LOCK_SECONDS);
            $deadline = microtime(true) + self::LOCK_WAIT_MS / 1000;

            do {
                if ($lock->get()) {
                    return $lock;
                }

                usleep(self::LOCK_POLL_MS * 1000);
            } while (microtime(true) < $deadline);
        } catch (Throwable) {
            // ロックが使えない（Redis 障害など）。握りつぶして直接読みに進む
        }

        return null;
    }

    /**
     * ロックを手放す。失敗しても有効期限で消えるので握りつぶす
     */
    private static function releaseLock(mixed $lock): void
    {
        if ($lock === null) {
            return;
        }

        try {
            $lock->release();
        } catch (Throwable) {
            // 有効期限（LOCK_SECONDS）で自然に消える
        }
    }

    /**
     * キャッシュに既にある値を取る。無いときは null（$degrade のとき、読めなくても null）
     */
    private static function peek(mixed $store, string $cacheKey, bool $degrade): mixed
    {
        try {
            return $store->get($cacheKey);
        } catch (Throwable $e) {
            if (! $degrade) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * 保存する。$degrade のとき、失敗しても握りつぶす（結果は呼び出し側が返す）
     */
    private static function put(mixed $store, string $cacheKey, mixed $value, int $ttl, bool $degrade): void
    {
        try {
            $store->put($cacheKey, $value, $ttl);
        } catch (Throwable $e) {
            if (! $degrade) {
                throw $e;
            }
        }
    }
}
