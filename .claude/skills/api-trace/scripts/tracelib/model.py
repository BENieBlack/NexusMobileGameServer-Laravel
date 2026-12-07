"""trace.json の組み立て・代表の選び方・呼び出しの束ね・集計（ネットワーク不要）。

サーバーの JSON（schema 1 と 2。api/app/Debug/LatencyTrace/README.md、schema 2 は docs/design/api-trace/design.md 6.1）から、未知のキーを落として
スキーマにある値だけを持つ。値（SQL のバインド値・Redis の値・ヘッダー・本文）はスキーマに無いので持たない。
"""
import math
import re

SCHEMA = 1  # このスキルが書き出す既定の schema（spans が無い trace.json）
SCHEMA_SPANS = 2  # spans を持つ schema
READABLE_SCHEMAS = (1, 2)  # 読める schema。これより新しい値は spans を無視して警告にする
SPAN_KINDS = ("middleware", "controller", "usecase", "transaction", "repository", "custom")
MAX_SPANS = 2000  # サーバーの上限（design 6.1）に合わせる
MAX_SPAN_LABEL = 200
KINDS = ("sql", "redis", "master_cache")
SECTION_KINDS = ("boot", "routing", "response", "terminate")
TX_EVENTS = ("begin", "commit", "rollback")
RESULTS = ("hit", "miss")
MAX_LABEL = 400
MAX_STACK = 3
TOP_N = 30

_CTRL = re.compile(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]")
# 二重防御（サーバーの SqlNormalizer・KeyNormalizer が本来の防御。ここは取りこぼしへの保険）
_SQL_STR = re.compile(r"'(?:[^'\\]|\\.|'')*'|\"(?:[^\"\\]|\\.|\"\")*\"")
_SQL_NUM = re.compile(r"(?<![\w`.])-?\d+(?:\.\d+)?(?![\w`])")
_UUID = re.compile(r"[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}")
_IP = re.compile(r"\b\d{1,3}(?:\.\d{1,3}){3}\b|\b(?:[0-9a-fA-F]{1,4}:){2,7}[0-9a-fA-F]{1,4}\b")
_EMAIL = re.compile(r"[\w.+-]+@[\w-]+(?:\.[\w-]+)+")
_LONG = re.compile(r"(?<![\w{])(?=[A-Za-z0-9+/=-]*\d)(?=[A-Za-z0-9+/=-]*[A-Za-z])[A-Za-z0-9+/=-]{20,}(?![\w}])")  # 数字と英字が混ざる 20 文字以上（_ を含む表名は対象外）


class TraceFormatError(Exception):
    pass


MAX_NUM = 1e12  # ms・バイトとして現実的な上限。巨大整数での OverflowError を避けるため float 化の前に比べる


def _num(v, default=0.0):
    if isinstance(v, bool) or not isinstance(v, (int, float)):
        return default
    if isinstance(v, int):
        return float(v) if abs(v) <= MAX_NUM else default
    return round(v, 3) if math.isfinite(v) and abs(v) <= MAX_NUM else default


def _str(v, limit=MAX_LABEL):
    if not isinstance(v, str):
        return None
    return _CTRL.sub("", v)[:limit]


def _scrub_label(kind, s):
    """label の再確認。SQL は文字列・数値リテラルを ?、それ以外（キー・コマンド）は UUID・IP・メール・長い英数字列を {id} に。"""
    if kind == "sql":
        s = _SQL_STR.sub("?", s)
        return _SQL_NUM.sub("?", s)
    s = _EMAIL.sub("{id}", s)
    s = _UUID.sub("{id}", s)
    s = _IP.sub("{ip}", s)
    return _LONG.sub("{id}", s)


def _path(v):
    """呼び出し元。絶対パス（/ や C:\\ で始まる）は捨てる。サーバーは相対にしているが念のため。"""
    s = _str(v, 300)
    if s is None or s.startswith("/") or re.match(r"^[A-Za-z]:[\\/]", s) or s.startswith("\\"):
        return None
    return s


_SPAN_LABEL = re.compile(r"^[A-Za-z_][A-Za-z0-9_\\]*(?:::[A-Za-z_][A-Za-z0-9_]*)?…?$")
_SPAN_ALIAS = re.compile(r"[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)?")  # ミドルウェアの別名（auth.token など）。kind が middleware のときだけ
_SPAN_CTRL = re.compile(r"[\x00-\x1f\x7f]")
_SPAN_FIXED = ("(anonymous)", "{closure}", "…")


def _is_int(v):
    return isinstance(v, int) and not isinstance(v, bool)


def _span_label(v, kind=None):
    """区間のラベル。FQCN（::メソッド）・別名・固定語だけ通し、それ以外は先頭の名前＋… に落とす（値・パス・ID 様を残さない）。"""
    s = _str(v, MAX_SPAN_LABEL)
    s = _SPAN_CTRL.sub("", s) if s else s
    if not s:
        return "…"
    if s in _SPAN_FIXED:
        return s
    alias = kind == "middleware" and len(s) <= 60 and _SPAN_ALIAS.fullmatch(s)
    if (_SPAN_LABEL.fullmatch(s) or alias) and _scrub_label("redis", s) == s:
        return s
    m = re.match(r"[A-Za-z_][A-Za-z0-9_]*", s)
    return (m.group(0) + "…") if m else "…"


def _finite_nonneg(v):
    if isinstance(v, bool) or not isinstance(v, (int, float)):
        return False
    return (v <= MAX_NUM and v >= 0) if isinstance(v, int) else (math.isfinite(v) and 0 <= v <= MAX_NUM)


def _sanitize_spans(raw_spans, warnings):
    """schema 2 の spans[]。形が壊れていれば（親が無い・循環・負の時間など）全部捨てて警告。上限超過は前から残す。
    1 つでも壊れていると全部捨てるのは、親子（parent）の木が欠けると入れ子・self の計算が誤るため（部分的に残さない）。
    戻り値: (spans, 超過で切ったか)。"""
    if not isinstance(raw_spans, list):
        if raw_spans is not None:
            warnings.append("spans が配列ではないので無視しました")
        return [], False
    spans, seen, last = [], set(), -1
    for r in raw_spans:
        ok = (isinstance(r, dict) and _is_int(r.get("id")) and r["id"] > last
              and (r.get("parent") is None or (_is_int(r.get("parent")) and r["parent"] in seen))
              and _finite_nonneg(r.get("start_ms")) and _finite_nonneg(r.get("ms")))
        if not ok:
            # id は昇順＝開始順で、親は必ず先にある（循環できない）。1 つでも壊れていれば木として信用しない
            warnings.append("spans の形が不正（親が無い・循環・負の時間・id の順など）なので spans を無視しました")
            return [], False
        last = r["id"]
        seen.add(r["id"])
        spans.append({"id": r["id"], "parent": r.get("parent"),
                      "kind": r.get("kind") if r.get("kind") in SPAN_KINDS else "custom",
                      "label": _span_label(r.get("label"), r.get("kind")),
                      "start_ms": _num(r["start_ms"]), "ms": _num(r["ms"])})
    if len(spans) > MAX_SPANS:
        warnings.append("spans が %d 件を超えたので前から %d 件だけ残しました" % (MAX_SPANS, MAX_SPANS))
        return spans[:MAX_SPANS], True
    return spans, False


def sanitize_trace(raw):
    """サーバーの 1 回分の JSON → スキーマにあるキーだけの dict。schema が違う・形が壊れていれば TraceFormatError。"""
    if not isinstance(raw, dict):
        raise TraceFormatError("トレースが JSON のオブジェクトではありません")
    schema = raw.get("schema")
    warnings = [w for w in (_str(x, 200) for x in (raw.get("warnings") or [])[:10]) if w] \
        if isinstance(raw.get("warnings"), list) else []
    if not _is_int(schema) or schema < 1:
        raise TraceFormatError("トレースの schema が %r です（このスキルは %s を読めます）" % (schema, "・".join(map(str, READABLE_SCHEMAS))))
    if schema > max(READABLE_SCHEMAS):
        warnings.append("schema %d は未知の新しい値なので、spans を無視して schema 1 のキーだけ読みました" % schema)
    spans, spans_cut = [], False
    if schema == SCHEMA_SPANS:
        spans, spans_cut = _sanitize_spans(raw.get("spans"), warnings)
    ids = {sp["id"] for sp in spans}
    sections = []
    for s in raw.get("sections") or []:
        if isinstance(s, dict) and s.get("kind") in SECTION_KINDS:
            sections.append({"kind": s["kind"], "start_ms": _num(s.get("start_ms")), "end_ms": _num(s.get("end_ms"))})
    calls = []
    for c in raw.get("calls") or []:
        if not isinstance(c, dict) or c.get("kind") not in KINDS:
            continue
        stack = [p for p in (_path(x) for x in (c.get("stack") or [])[:MAX_STACK]) if p]
        calls.append({
            "kind": c["kind"], "start_ms": _num(c.get("start_ms")), "ms": _num(c.get("ms")),
            "connection": _str(c.get("connection"), 40),
            "label": _scrub_label(c["kind"], _str(c.get("label")) or ""),
            "caller": _path(c.get("caller")), "stack": stack,
            "result": c.get("result") if c.get("result") in RESULTS else None,
            "span": c.get("span") if schema == SCHEMA_SPANS and _is_int(c.get("span")) and c.get("span") in ids else None,
        })
    tx = [{"event": t["event"], "at_ms": _num(t.get("at_ms"))}
          for t in (raw.get("tx") or []) if isinstance(t, dict) and t.get("event") in TX_EVENTS]
    mem = raw.get("memory_peak_bytes")
    total = _num(raw.get("total_ms"))
    return {
        "total_ms": total,
        "total_with_terminate_ms": _num(raw.get("total_with_terminate_ms"), total),
        "memory_peak_bytes": int(mem) if isinstance(mem, int) and not isinstance(mem, bool) else 0,
        "truncated": raw.get("truncated") is True,
        "sections": sections, "calls": calls, "tx": tx,
        # schema 2（design 6.1）。画像側はまだ使わず保持するだけ（PR 5 で使う）
        "schema": SCHEMA_SPANS if schema == SCHEMA_SPANS else SCHEMA,
        "spans": spans, "spans_truncated": spans_cut or (schema == SCHEMA_SPANS and raw.get("spans_truncated") is True),
        "warnings": warnings,
    }


def representative_index(traces):
    """total_ms が中央値の回（偶数回なら中央 2 つのうち速い方）。"""
    if not traces:
        raise ValueError("traces が空です")
    order = sorted(range(len(traces)), key=lambda i: (traces[i]["total_ms"], i))
    return order[(len(order) - 1) // 2]


def _schema1_shape(t):
    """schema 1 の trace.json 用に schema 2 で足したキーを外す（警告があるときだけ warnings を残す）。"""
    o = {k: v for k, v in t.items() if k not in ("schema", "spans", "spans_truncated", "warnings")}
    o["calls"] = [{k: v for k, v in c.items() if k != "span"} for c in t["calls"]]
    if t["warnings"]:
        o["warnings"] = t["warnings"]
    return o


def build_trace_json(spec, traces):
    """設計 6 節の trace.json。traces は sanitize 済み。"""
    schema = SCHEMA_SPANS if any(t.get("schema") == SCHEMA_SPANS for t in traces) else SCHEMA
    out = [sanitize_trace(dict(t, schema=t.get("schema", SCHEMA))) for t in traces]
    if schema == SCHEMA:
        out = [_schema1_shape(t) for t in out]  # schema 1 の書き出しは従来（設計 6 節）のキーだけ
    return {
        "schema": schema, "name": spec["name"], "method": spec["method"], "path": spec["path"],
        "runs": len(traces), "representative": representative_index(traces), "traces": out,
    }


def load_trace_json(data):
    """書き出した trace.json を読み直す（未知のキーは落とす）。"""
    schema = data.get("schema") if isinstance(data, dict) else None
    if not _is_int(schema) or schema < 1:
        raise TraceFormatError("trace.json の schema が違います")
    # 各 trace は文書全体の schema で読む（3 以上なら spans は無視して警告）
    traces = [sanitize_trace(dict(t, schema=schema)) for t in data.get("traces") or [] if isinstance(t, dict)]
    if not traces:
        raise TraceFormatError("trace.json に traces がありません")
    rep = data.get("representative")
    if not isinstance(rep, int) or isinstance(rep, bool) or not 0 <= rep < len(traces):
        rep = representative_index(traces)
    return {"schema": SCHEMA_SPANS if schema == SCHEMA_SPANS else SCHEMA, "name": _str(data.get("name"), 100) or "api",
            "method": _str(data.get("method"), 10) or "", "path": _str(data.get("path"), 200) or "",
            "runs": len(traces), "representative": rep, "traces": traces}


def group_calls(calls):
    """同じ (kind, label, caller) が連続する呼び出しを 1 行にまとめる。時間は合計、開始は最初。

    戻り値の要素: kind, label, caller, stack, connection, count, ms, start_ms, end_ms, hits, misses, result。
    """
    groups = []
    for c in calls:
        g = groups[-1] if groups else None
        if g and (g["kind"], g["label"], g["caller"]) == (c["kind"], c["label"], c["caller"]):
            g["count"] += 1
            g["ms"] = round(g["ms"] + c["ms"], 3)
            g["end_ms"] = max(g["end_ms"], c["start_ms"] + c["ms"])
        else:
            g = {"kind": c["kind"], "label": c["label"], "caller": c["caller"], "stack": c["stack"],
                 "connection": c["connection"], "count": 1, "ms": c["ms"], "start_ms": c["start_ms"],
                 "end_ms": c["start_ms"] + c["ms"], "hits": 0, "misses": 0}
            groups.append(g)
        if c["result"] == "hit":
            g["hits"] += 1
        elif c["result"] == "miss":
            g["misses"] += 1
    for g in groups:
        g["result"] = ("miss" if g["misses"] and not g["hits"] else "hit" if g["hits"] and not g["misses"]
                       else "mixed" if g["hits"] and g["misses"] else None)
    return groups


def top_groups(groups, n=TOP_N):
    """時間の長い上位 n 行（時間が同じなら早い方）と、残り。
    戻り値: (kept を時間順, kept を時間の長い順, rest={"groups","count","ms"})。"""
    ranked = sorted(range(len(groups)), key=lambda i: (-groups[i]["ms"], i))
    keep = set(ranked[:n])
    rest = [g for i, g in enumerate(groups) if i not in keep]
    by_time = [g for i, g in enumerate(groups) if i in keep]
    by_ms = [groups[i] for i in ranked[:n]]
    return by_time, by_ms, {"groups": len(rest), "count": sum(g["count"] for g in rest),
                            "ms": round(sum(g["ms"] for g in rest), 3)}


def metrics(trace):
    """1 回分の集計（カード用）。"""
    def agg(kind):
        cs = [c for c in trace["calls"] if c["kind"] == kind]
        return {"count": len(cs), "ms": sum(c["ms"] for c in cs), "misses": sum(1 for c in cs if c["result"] == "miss")}
    sql, redis, master = agg("sql"), agg("redis"), agg("master_cache")
    # 時間の引き算に使うのは応答までの呼び出し（start_ms < total_ms）だけ。後処理中の呼び出しは total_ms に含まれない
    inside = [c for c in trace["calls"] if c["start_ms"] < trace["total_ms"]]
    io = sum(c["ms"] for c in inside)
    boot_end = next((s["end_ms"] for s in trace["sections"] if s["kind"] == "boot"), 0.0)
    io_after_boot = sum(c["ms"] for c in inside if c["start_ms"] >= boot_end)
    return {
        "sql": sql, "redis": redis, "master": master,
        "php_ms": max(trace["total_ms"] - io, 0.0),
        "other_ms": max(trace["total_ms"] - boot_end - io_after_boot, 0.0),
        "memory_peak_bytes": trace["memory_peak_bytes"], "total_ms": trace["total_ms"],
    }


def average_metrics(traces):
    ms = [metrics(t) for t in traces]
    n = float(len(ms))

    def avg(f):
        return sum(f(m) for m in ms) / n
    out = {}
    for k in ("sql", "redis", "master"):
        out[k] = {f: avg(lambda m, k=k, f=f: m[k][f]) for f in ("count", "ms", "misses")}
    for k in ("php_ms", "other_ms", "total_ms"):
        out[k] = avg(lambda m, k=k: m[k])
    out["memory_peak_bytes"] = max(m["memory_peak_bytes"] for m in ms)
    return out
