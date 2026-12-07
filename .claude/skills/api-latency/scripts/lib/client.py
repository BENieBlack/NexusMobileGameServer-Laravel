"""HTTP 呼び出し（標準ライブラリの http.client。接続は使い回す）と計測。"""
import http.client
import json
import time
from urllib.parse import urlencode

from . import auth as authlib
from . import safety


class Client:
    def __init__(self, base_url, timeout=30.0, platform="Apple"):
        self.scheme, self.host, self.port = safety.check_base_url(base_url)
        self.timeout = timeout
        self.platform = platform
        self.token = None
        self._conn = None

    def _connect(self):
        cls = http.client.HTTPSConnection if self.scheme == "https" else http.client.HTTPConnection
        self._conn = cls(self.host, self.port, timeout=self.timeout)

    def close(self):
        if self._conn:
            self._conn.close()
            self._conn = None

    def raw(self, method, path, query=None, body_text=None, headers=None):
        """1 回呼ぶ。(status, parsed_json_or_None, elapsed_ms) を返す。接続失敗は OSError。"""
        status, parsed, elapsed, _ = self.raw_with_headers(method, path, query, body_text, headers)
        return status, parsed, elapsed

    def raw_with_headers(self, method, path, query=None, body_text=None, headers=None):
        """raw() に応答ヘッダーを足す。(status, parsed, elapsed_ms, resp_headers) を返す。
        resp_headers は名前を小文字にした dict（同名の複数行は ", " でつなぐ）。api-trace が再利用する。"""
        if query:
            path = path + "?" + urlencode(query)
        for attempt in (0, 1):
            if self._conn is None:
                self._connect()
            t0 = time.perf_counter()
            try:
                self._conn.request(method, path, body=body_text, headers=headers or {})
                resp = self._conn.getresponse()
                data = resp.read()
                elapsed = (time.perf_counter() - t0) * 1000.0
                break
            except (http.client.HTTPException, ConnectionError):
                self.close()
                if attempt:
                    raise
        try:
            parsed = json.loads(data.decode("utf-8")) if data else None
        except ValueError:
            parsed = None
        resp_headers = {}
        for k, v in resp.getheaders():
            k = k.lower()
            resp_headers[k] = resp_headers[k] + ", " + v if k in resp_headers else v
        return resp.status, parsed, elapsed, resp_headers

    def call(self, spec):
        """シナリオの 1 呼び出しを実行する。(ok, status, elapsed_ms) を返す。"""
        method = spec["method"]
        body_text = None
        if method != "GET":
            body_text = json.dumps(spec.get("body") or {}, ensure_ascii=False)
        headers = authlib.request_headers(
            token=self.token if spec.get("auth") else None,
            idempotent=bool(spec.get("idempotent")), platform=self.platform)
        status, parsed, ms = self.raw(method, spec["path"], spec.get("query"), body_text, headers)
        return is_ok(status, parsed), status, ms


def is_ok(status, parsed):
    """200 かつ error_code なしだけを成功とする。"""
    if status != 200:
        return False
    if isinstance(parsed, dict) and "error_code" in parsed:
        return False
    return True
