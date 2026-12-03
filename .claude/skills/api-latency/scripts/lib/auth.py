"""CLIENT_SECRET の読み取り、sign_up の署名、リクエストヘッダー。

秘密鍵・トークン・端末 ID はログにも結果にも出さない。
"""
import hashlib
import hmac
import os
import time
import uuid


def sign(secret, timestamp, nonce, body):
    """HMAC-SHA256。署名対象は `timestamp:nonce:body`（body は送る文字列そのまま）。"""
    msg = "%s:%s:%s" % (timestamp, nonce, body)
    return hmac.new(secret.encode("utf-8"), msg.encode("utf-8"), hashlib.sha256).hexdigest()


def read_env_value(env_path, key):
    """.env から key の値を読む（無ければ None）。"""
    try:
        with open(env_path, encoding="utf-8") as f:
            for line in f:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                if k.strip() == key:
                    v = v.strip()
                    if len(v) >= 2 and v[0] == v[-1] and v[0] in "\"'":
                        v = v[1:-1]
                    return v
    except OSError:
        return None
    return None


def find_client_secret(repo_root):
    """環境変数 CLIENT_SECRET → <repo>/.env → <repo>/api/.env の順。"""
    v = os.environ.get("CLIENT_SECRET")
    if v:
        return v
    for rel in (".env", os.path.join("api", ".env")):
        v = read_env_value(os.path.join(repo_root, rel), "CLIENT_SECRET")
        if v:
            return v
    return None


def sign_up_headers(secret, body, platform="Apple", now=None, nonce=None):
    ts = str(int(now if now is not None else time.time()))
    nonce = nonce or uuid.uuid4().hex
    return {
        "X-Client-Timestamp": ts,
        "X-Client-Nonce": nonce,
        "X-Client-Signature": sign(secret, ts, nonce, body),
        "X-Platform": platform,
    }


def request_headers(token=None, idempotent=False, platform="Apple"):
    h = {"Accept": "application/json", "Content-Type": "application/json", "X-Platform": platform}
    if token:
        h["Authorization"] = "Bearer " + token
    if idempotent:
        # このサーバーの冪等キーのヘッダー名（IdempotencyMiddleware）。毎回新しい UUID
        h["X-Unique-Request-Identifier"] = str(uuid.uuid4())
    return h
