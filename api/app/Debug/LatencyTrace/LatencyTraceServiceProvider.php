<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\ServiceProvider;

/**
 * api-trace の記録の仕組みを登録する。local / testing のときだけ。production・qa では何も登録しない
 * （ヘッダーが付いても何も起きず、取得ルートは 404）。AppServiceProvider には書かない。
 *
 * 登録処理は環境を引数で受けるクラスメソッド（registerFor）に切り出してあり、テストで production を渡して確かめる。
 */
final class LatencyTraceServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    public const ENABLED_ENVIRONMENTS = ['local', 'testing'];

    public function register(): void
    {
        self::registerFor($this->app, $this->app->environment());
    }

    public static function isEnabledFor(string $environment): bool
    {
        return in_array($environment, self::ENABLED_ENVIRONMENTS, true);
    }

    /**
     * @return bool 登録したか（無効な環境では false で、何も登録しない）
     */
    public static function registerFor(Application $app, string $environment): bool
    {
        if (! self::isEnabledFor($environment)) {
            return false;
        }

        $app->singleton(TraceStore::class, fn (Application $app): TraceStore => new TraceStore($app->make(RedisFactory::class)));
        $app->singleton(TraceRecorder::class, fn (Application $app): TraceRecorder => new TraceRecorder(
            $app,
            new KeyNormalizer,
            new SqlNormalizer,
            new CallerResolver,
            $app->make(TraceStore::class),
        ));

        // route:cache 済みのときは登録しない（キャッシュ側に含まれる／含まれない。local ではルートをキャッシュしない運用）
        if (! $app->routesAreCached()) {
            $app->make('router')
                ->prefix('api')
                ->post('debug/latency-trace/get', [TraceController::class, 'get'])
                ->name('debug.latency-trace.get');
        }

        $app->booted(function (Application $app): void {
            BootClock::mark();

            // グローバルミドルウェアの先頭に足す（ヘッダーのあるリクエストだけ、ここで記録を始める）
            // 束ねられているのは契約（Contracts\Http\Kernel）。実体のクラス名で make すると別のインスタンスになる
            /** @var Kernel $kernel */
            $kernel = $app->make(HttpKernelContract::class);
            $kernel->prependMiddleware(RecordTraceMiddleware::class);
        });

        return true;
    }
}
