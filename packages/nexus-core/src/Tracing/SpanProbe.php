<?php

declare(strict_types=1);

namespace Nexus\Core\Tracing;

use Closure;
use Throwable;

/**
 * 処理の区間（span）を計るための、中立の静的ハンドラの入れ物。
 *
 * ハンドラは既定で null（本番・通常のリクエスト）。このとき enter/leave/run のコストは
 * 静的プロパティの読み出しと null 分岐 1 回だけで、何も記録しない。
 * ハンドラを差すのは開発用の記録の仕組みだけで、このクラスは App\ を参照しない。
 *
 * ハンドラは `Closure(string $kind, string $label): (Closure(): void)|null`。区間の開始で呼ばれ、
 * 終了時に呼ぶ closure（無ければ null）を返す。ラベルは `クラス名::メソッド名` の文字列だけで、値・引数は渡さない。
 * ハンドラの失敗は握りつぶし、包んだ処理の例外はそのまま上へ出す。
 */
final class SpanProbe
{
    /** @var (Closure(string, string): ?Closure)|null */
    private static ?Closure $handler = null;

    /**
     * @param  (Closure(string, string): ?Closure)|null  $handler
     */
    public static function setHandler(?Closure $handler): void
    {
        self::$handler = $handler;
    }

    /** ハンドラを外す（リクエストの先頭・終わり・テストの tearDown で呼ぶ） */
    public static function reset(): void
    {
        self::$handler = null;
    }

    public static function isEnabled(): bool
    {
        return self::$handler !== null;
    }

    /**
     * 区間を始める。戻り値は leave() に渡す。無効なときは null（何もしない）。
     *
     * @param  string  $kind  controller / usecase / transaction / repository / custom
     * @param  string|null  $method  あれば `$class::$method` をラベルにする（無効なときは連結もしない）
     * @return (Closure(): void)|null
     */
    public static function enter(string $kind, string $class, ?string $method = null): ?Closure
    {
        $handler = self::$handler;

        if ($handler === null) {
            return null;
        }

        try {
            return $handler($kind, $method === null ? $class : $class.'::'.$method);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  (Closure(): void)|null  $leave  enter() の戻り値
     */
    public static function leave(?Closure $leave): void
    {
        if ($leave === null) {
            return;
        }

        try {
            $leave();
        } catch (Throwable) {
            // 記録の失敗でリクエストを壊さない
        }
    }

    /**
     * 処理を区間で包む。無効なときは $fn() をそのまま返す。
     *
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function run(string $label, Closure $fn, string $kind = 'custom'): mixed
    {
        if (self::$handler === null) {
            return $fn();
        }

        $leave = self::enter($kind, $label);

        try {
            return $fn();
        } finally {
            self::leave($leave);
        }
    }
}
