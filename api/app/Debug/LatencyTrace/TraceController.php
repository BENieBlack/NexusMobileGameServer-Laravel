<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST /api/debug/latency-trace/get（local / testing だけ登録）。保存したトレースの JSON をそのまま返す。
 * trace_id は UUID 形式だけ受け付け、読むキーは `latency-trace:{id}` に固定する。読み取り後も消さない（TTL まで残す）。
 */
final class TraceController
{
    public function __construct(private readonly TraceStore $store) {}

    public function get(Request $request): Response
    {
        $traceId = $request->input('trace_id');

        if (! is_string($traceId) || ! Str::isUuid($traceId)) {
            return response()->json(['message' => 'trace_id は UUID 形式で指定してください'], 422);
        }

        $json = $this->store->get($traceId);

        if ($json === null) {
            return response()->json(['message' => 'トレースが見つかりません（期限切れの可能性があります）'], 404);
        }

        return response($json, 200, ['Content-Type' => 'application/json']);
    }
}
