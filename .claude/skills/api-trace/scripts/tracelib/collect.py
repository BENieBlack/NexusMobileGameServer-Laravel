"""記録の取得。対象 API を `X-Latency-Trace: 1` 付きで呼び、応答の ID で取得ルートから JSON を取る。"""
import json
import time
import uuid

from . import model, paths

paths.use_latency_lib()
from lib import auth as authlib  # noqa: E402
from lib import client as clientlib  # noqa: E402

TRACE_HEADER = "X-Latency-Trace"
TRACE_ID_HEADER = "x-latency-trace-id"
GET_PATH = "/api/debug/latency-trace/get"
RETRIES = 5
RETRY_WAIT = 0.1


class TraceUnavailable(Exception):
    pass


def _is_uuid(s):
    try:
        return str(uuid.UUID(s)) == s.lower()
    except (ValueError, AttributeError, TypeError):
        return False


def fetch_trace(client, trace_id, sleep=time.sleep):
    """取得ルートから 1 回分の JSON を取る。保存は terminating なので、無ければ 100 ms 間隔で最大 5 回再試行。"""
    body = json.dumps({"trace_id": trace_id})
    headers = authlib.request_headers(platform=client.platform)
    status = None
    for attempt in range(RETRIES + 1):
        status, parsed, _, _ = client.raw_with_headers("POST", GET_PATH, None, body, headers)
        if status == 200 and isinstance(parsed, dict):
            return parsed
        if status != 404:
            break
        if attempt < RETRIES:
            sleep(RETRY_WAIT)
    raise TraceUnavailable("トレースを取得できませんでした（HTTP %s）" % status)


def call_traced(client, spec, sleep=time.sleep):
    """シナリオの 1 呼び出しをトレース付きで実行する。(ok, status, elapsed_ms, 記録 or None) を返す。"""
    method = spec["method"]
    body_text = None if method == "GET" else json.dumps(spec.get("body") or {}, ensure_ascii=False)
    headers = authlib.request_headers(token=client.token if spec.get("auth") else None,
                                      idempotent=bool(spec.get("idempotent")), platform=client.platform)
    headers[TRACE_HEADER] = "1"
    status, parsed, ms, resp = client.raw_with_headers(method, spec["path"], spec.get("query"), body_text, headers)
    ok = clientlib.is_ok(status, parsed)
    trace_id = resp.get(TRACE_ID_HEADER)
    if not trace_id:
        raise TraceUnavailable("応答に X-Latency-Trace-Id が付きません。APP_ENV が local / testing か、api が最新のコードかを確かめてください"
                               "（それ以外の環境では記録が無効です）")
    if not _is_uuid(trace_id):
        raise TraceUnavailable("X-Latency-Trace-Id が UUID ではありません")
    raw = fetch_trace(client, trace_id, sleep)
    try:
        return ok, status, ms, model.sanitize_trace(raw)
    except model.TraceFormatError as e:
        raise TraceUnavailable(str(e))


def measure_api(client, spec, runs=3, warmup=1, sleep=time.sleep, log=None):
    """before を 1 回 → ウォームアップ → 計測。成功した回の記録（sanitize 済み）のリストを返す。

    ウォームアップはトレース付きでなく通常の呼び出し（マスターのキャッシュを温めるため）。"""
    for b in spec["before"]:
        ok, status, _ = client.call(b)
        if not ok and log:
            log("  警告: %s の before が失敗（HTTP %s）" % (spec["name"], status))
    for _ in range(warmup):
        client.call(spec)
    traces = []
    for _ in range(runs):
        ok, status, _, trace = call_traced(client, spec, sleep)
        if ok:
            traces.append(trace)
        elif log:
            log("  警告: %s が失敗（HTTP %s）。この回は使いません" % (spec["name"], status))
    return traces
