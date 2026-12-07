<?php

declare(strict_types=1);

namespace Tests\Feature\Debug\LatencyTrace;

use App\Debug\LatencyTrace\CallerResolver;
use App\Debug\LatencyTrace\KeyNormalizer;
use App\Debug\LatencyTrace\LatencyTraceServiceProvider;
use App\Debug\LatencyTrace\RecordTraceMiddleware;
use App\Debug\LatencyTrace\SqlNormalizer;
use App\Debug\LatencyTrace\TraceRecorder;
use App\Debug\LatencyTrace\TraceStore;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * 記録の失敗が本体のリクエストに漏れないこと、無効な環境ではミドルウェアも何もしないこと。
 */
class RecordTraceMiddlewareTest extends TestCase
{
    #[Test]
    public function 記録の開始で例外が出てもヘッダー付きリクエストは成功する(): void
    {
        $this->app->singleton(TraceRecorder::class, fn () => $this->recorderWithClock(function (): float {
            throw new \RuntimeException('clock failure');
        }));
        Route::post('api/_trace_ok', fn () => response()->json(['ok' => true]));

        $response = $this->withHeader('X-Latency-Trace', '1')->postJson('api/_trace_ok');

        $response->assertOk()->assertExactJson(['ok' => true]);
        $this->assertNull($response->headers->get('X-Latency-Trace-Id'));
    }

    #[Test]
    public function 記録中のリスナーで例外が出ても本体は成功する(): void
    {
        $broken = false;
        $this->app->singleton(TraceRecorder::class, fn () => $this->recorderWithClock(function () use (&$broken): float {
            if ($broken) {
                throw new \RuntimeException('clock failure');
            }

            return microtime(true);
        }));
        Route::post('api/_trace_listener', function () use (&$broken) {
            // begin() が済んだ後から時計が壊れる → SQL・Cache・RequestHandled・terminating のリスナーが例外を出す
            $broken = true;
            DB::connection('system')->select('select 1 as a');
            cache()->store('redis')->get('sys:x:y');

            return response()->json(['ok' => true]);
        });

        $response = $this->withHeader('X-Latency-Trace', '1')->postJson('api/_trace_listener');

        $response->assertOk()->assertExactJson(['ok' => true]);
    }

    #[Test]
    public function 無効な環境ではミドルウェア単体でも何もしない(): void
    {
        $app = new Application(base_path());
        $app->instance('files', new Filesystem);
        LatencyTraceServiceProvider::registerFor($app, 'production');

        $request = Request::create('/x', 'POST', server: ['HTTP_X_LATENCY_TRACE' => '1']);
        $called = false;

        $response = (new RecordTraceMiddleware($app))->handle($request, function () use (&$called): Response {
            $called = true;

            return new Response('ok');
        });

        $this->assertTrue($called);
        $this->assertSame('ok', $response->getContent());
        $this->assertNull($response->headers->get('X-Latency-Trace-Id'));
        $this->assertFalse($app->bound(TraceRecorder::class));
        $this->assertSame([], $app->make('events')->getListeners(QueryExecuted::class));
    }

    #[Test]
    public function ヘッダーが無ければミドルウェアは記録クラスを作らない(): void
    {
        $app = new Application(base_path());

        (new RecordTraceMiddleware($app))->handle(Request::create('/x', 'POST'), fn (): Response => new Response('ok'));

        $this->assertFalse($app->resolved(TraceRecorder::class));
    }

    /**
     * @param  \Closure(): float  $clock
     */
    private function recorderWithClock(\Closure $clock): TraceRecorder
    {
        return new TraceRecorder(
            $this->app,
            new KeyNormalizer,
            new SqlNormalizer,
            new CallerResolver,
            new TraceStore($this->app->make(RedisFactory::class)),
            $clock,
        );
    }
}
