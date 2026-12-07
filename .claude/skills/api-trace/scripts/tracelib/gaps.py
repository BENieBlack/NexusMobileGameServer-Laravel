"""隙間（呼び出しの間の時間）の帰属（設計 4.4。純関数・標準ライブラリのみ）。

入力は model.sanitize_trace 済みの 1 回分。response 区間 [R0, R1] を、呼び出しの [start, end] で埋めていき、
呼び出しに入らない時間（隙間）を「次の呼び出しの帰属先」へ寄せる。隙間は PHP の処理だけでなく未計測を含む（推定）。
"""
import os

TINY_MS = 0.05
UNKNOWN = "呼び出し元不明"
TRUNCATED_WARNING = "呼び出しが打ち切られたため、最後の呼び出しの後（応答作成）は求められません"


def _file(frame):
    return frame.rsplit(":", 1)[0]


def class_name(frame):
    """ファイル名の末尾（拡張子なし）。表示上の集約単位。"""
    if not frame:
        return UNKNOWN
    return os.path.splitext(os.path.basename(_file(frame)))[0]


def is_base_frame(frame):
    """基底クラスのフレーム（packages/ 配下、または _Base で始まるファイル名）。"""
    f = _file(frame)
    return f.startswith("packages/") or os.path.basename(f).startswith("_Base")


def is_business_frame(frame):
    f = _file(frame)
    return f.startswith("app/") and not os.path.basename(f).startswith("_Base")


def owner_of(call):
    """帰属先のフレームと、その積み上げ先（含む時間を足す上位フレーム）。caller が null なら (None, [])。"""
    caller, stack = call["caller"], call["stack"]
    if caller is None:
        return None, []
    if is_base_frame(caller):
        for i, fr in enumerate(stack):
            if is_business_frame(fr):
                return fr, stack[i + 1:]
    return caller, list(stack)


def compute(trace):
    """隙間の計算。戻り値は dict（available=False なら response 区間が無く、他の値は空）。"""
    resp = next((s for s in trace["sections"] if s["kind"] == "response"), None)
    empty = {"available": False, "gaps": [], "rows": [], "by_class": [], "micro_ms": 0.0, "micro_count": 0,
             "effective_ms": 0.0, "gap_ms": 0.0, "tail_ms": None, "tail_start_ms": None, "length_ms": 0.0,
             "php_ms": 0.0, "truncated": trace["truncated"], "warning": None,
             "routing_ms": _section_ms(trace, "routing"), "terminate_ms": _section_ms(trace, "terminate"),
             "call_eff": [0.0] * len(trace["calls"])}
    if resp is None or resp["end_ms"] <= resp["start_ms"]:
        return empty
    r0, r1 = resp["start_ms"], resp["end_ms"]
    ordered = sorted(range(len(trace["calls"])), key=lambda i: (trace["calls"][i]["start_ms"], i))
    cursor = r0
    gaps, micro_ms, micro_count, effective = [], 0.0, 0, 0.0
    call_eff = [0.0] * len(trace["calls"])  # 呼び出しごとの実効 ms（元の calls の順。spans.py が php_self の計算に使う）
    for i in ordered:
        c = trace["calls"][i]
        start, end = max(c["start_ms"], r0), min(c["start_ms"] + c["ms"], r1)
        if end - start <= 0:
            continue
        start = max(start, cursor)
        if start > cursor:
            gap = start - cursor
            if gap < TINY_MS:
                micro_ms += gap
                micro_count += 1
            else:
                owner, above = owner_of(c)
                gaps.append({"start_ms": cursor, "end_ms": start, "ms": gap, "owner": owner, "above": above,
                             "class": class_name(owner), "where": owner or UNKNOWN})
        call_eff[i] = max(cursor, end) - start
        effective += call_eff[i]
        cursor = max(cursor, end)
    truncated = trace["truncated"]
    tail = None if truncated else r1 - cursor
    gap_ms = sum(g["ms"] for g in gaps)
    return {
        "available": True, "r0": r0, "r1": r1, "length_ms": r1 - r0, "gaps": gaps,
        "rows": _rows(gaps), "by_class": _by_class(gaps),
        "micro_ms": micro_ms, "micro_count": micro_count, "effective_ms": effective, "gap_ms": gap_ms,
        "tail_ms": tail, "tail_start_ms": None if truncated else cursor,
        "php_ms": gap_ms + micro_ms + (tail or 0.0),
        "truncated": truncated, "warning": TRUNCATED_WARNING if truncated else None,
        "routing_ms": _section_ms(trace, "routing"), "terminate_ms": _section_ms(trace, "terminate"),
        "call_eff": call_eff,
    }


def _section_ms(trace, kind):
    return sum(s["end_ms"] - s["start_ms"] for s in trace["sections"] if s["kind"] == kind)


def _rows(gaps):
    """一覧用: 帰属先（ファイル:行）ごとに 1 行。回数＝隙間の数、ms＝合計。時間の長い順。"""
    rows = {}
    for g in gaps:
        r = rows.setdefault(g["where"], {"kind": "gap", "label": "処理（呼び出しの間）", "class": g["class"],
                                         "caller": g["owner"], "stack": [], "connection": None, "count": 0,
                                         "ms": 0.0, "result": None})
        r["count"] += 1
        r["ms"] += g["ms"]
    return sorted(rows.values(), key=lambda r: -r["ms"])


def _by_class(gaps):
    """クラス別: 自分の時間（帰属した隙間の合計）と含む時間（stack の上位フレームのクラスにも積み上げ）。"""
    acc = {}
    for g in gaps:
        a = acc.setdefault(g["class"], {"class": g["class"], "self_ms": 0.0, "incl_ms": 0.0})
        a["self_ms"] += g["ms"]
        for name in {g["class"]} | {class_name(f) for f in g["above"]}:
            acc.setdefault(name, {"class": name, "self_ms": 0.0, "incl_ms": 0.0})["incl_ms"] += g["ms"]
    return sorted(acc.values(), key=lambda a: (-a["self_ms"], -a["incl_ms"], a["class"]))
