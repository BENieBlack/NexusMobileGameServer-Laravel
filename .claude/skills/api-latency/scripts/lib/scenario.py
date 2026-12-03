"""シナリオ JSON の読み込みと検証。"""
import json

METHODS = ("GET", "POST", "PUT", "PATCH", "DELETE")


class ScenarioError(Exception):
    pass


def _check_call(c, where, allow_before):
    if not isinstance(c, dict):
        raise ScenarioError("%s: オブジェクトで書いてください" % where)
    allowed = {"method", "path", "query", "body", "auth", "idempotent"}
    if allow_before:
        allowed |= {"name", "before"}
    extra = set(c) - allowed
    if extra:
        raise ScenarioError("%s: 未知のキー %s" % (where, sorted(extra)))
    method = c.get("method")
    if method not in METHODS:
        raise ScenarioError("%s: method は %s のどれか" % (where, "/".join(METHODS)))
    path = c.get("path")
    if not isinstance(path, str) or not path.startswith("/"):
        raise ScenarioError("%s: path は / で始まる文字列" % where)
    for key in ("query", "body"):
        if key in c and not isinstance(c[key], dict):
            raise ScenarioError("%s: %s はオブジェクト" % (where, key))
    for key in ("auth", "idempotent"):
        if key in c and not isinstance(c[key], bool):
            raise ScenarioError("%s: %s は true/false" % (where, key))
    if c.get("idempotent") and method == "GET":
        raise ScenarioError("%s: GET に idempotent は付けられません" % where)
    if "body" in c and method == "GET":
        raise ScenarioError("%s: GET に body は付けられません（query を使う）" % where)


def validate(data):
    """検証して正規化した dict を返す。不正なら ScenarioError。"""
    if not isinstance(data, dict):
        raise ScenarioError("シナリオはオブジェクトで書いてください")
    name = data.get("name")
    if not isinstance(name, str) or not name:
        raise ScenarioError("name（シナリオ名）が必要です")
    apis = data.get("apis")
    if not isinstance(apis, list) or not apis:
        raise ScenarioError("apis は 1 件以上の配列")
    seen = set()
    out = []
    for i, a in enumerate(apis):
        where = "apis[%d]" % i
        _check_call(a, where, True)
        n = a.get("name")
        if not isinstance(n, str) or not n:
            raise ScenarioError("%s: name が必要です" % where)
        if n in seen:
            raise ScenarioError("%s: name '%s' が重複しています" % (where, n))
        seen.add(n)
        before = a.get("before", [])
        if not isinstance(before, list):
            raise ScenarioError("%s: before は配列" % where)
        for j, b in enumerate(before):
            _check_call(b, "%s.before[%d]" % (where, j), False)
        out.append({
            "name": n, "method": a["method"], "path": a["path"],
            "query": a.get("query", {}), "body": a.get("body", {}),
            "auth": a.get("auth", False), "idempotent": a.get("idempotent", False),
            "before": [{
                "method": b["method"], "path": b["path"],
                "query": b.get("query", {}), "body": b.get("body", {}),
                "auth": b.get("auth", False), "idempotent": b.get("idempotent", False),
            } for b in before],
        })
    return {"name": name, "description": data.get("description", ""), "apis": out}


def load(path):
    try:
        with open(path, encoding="utf-8") as f:
            data = json.load(f)
    except (OSError, ValueError) as e:
        raise ScenarioError("シナリオを読めません: %s" % e)
    return validate(data)
