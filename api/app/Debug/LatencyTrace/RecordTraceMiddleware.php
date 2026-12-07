<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Nexus\Core\Tracing\SpanProbe;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * グローバルミドルウェア（local / testing だけ先頭に足される）。ヘッダー X-Latency-Trace: 1 のリクエストだけ記録を始める。
 * ヘッダーが無いリクエストでは何もしない（リスナーを付けない）。
 */
final class RecordTraceMiddleware
{
    /** 記録クラスはヘッダーがあるときだけ作る（通常のリクエストでは作らない） */
    public function __construct(private readonly Application $app) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // 前のリクエストのハンドラを残さない（常駐プロセス対策）。ヘッダー有りのときは begin() が差し直す
        SpanProbe::reset();

        if ($request->headers->get(TraceRecorder::REQUEST_HEADER) === '1') {
            // 記録の失敗でリクエストを 500 にしない
            try {
                $this->app->make(TraceRecorder::class)->begin();
            } catch (Throwable) {
                // 握りつぶす
            }
        }

        return $next($request);
    }
}
