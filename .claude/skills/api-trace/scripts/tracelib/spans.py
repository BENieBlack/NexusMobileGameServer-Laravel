"""区間（span）の計算とタイムラインの行の組み立て（設計 4.5.4・7.1 の B。純関数・標準ライブラリのみ）。

入力は model.sanitize_trace 済みの 1 回分（schema 2 で spans が 1 件以上あるときだけ available）。
gaps.compute が出す呼び出しごとの実効 ms（4.4 の規則 2。重なりを除いた値）を使い、
  self      ＝ 区間の ms − 直接の子の区間の ms の合計
  php_self  ＝ self − その区間を span に持つ呼び出しの実効 ms の合計（負なら 0）
を各区間に求める。transaction 区間では、php_self のうち tx の印で分けられる BEGIN フェーズ・COMMIT フェーズ
（begin_ms・commit_ms。接続の確立・BEGIN/COMMIT の往復で、PHP のロジックではない）を別枠にし、php_self はそれを除いた値にする
（設計 4.5.4）。PHP 全体の分母などは仮置き（設計 Q15・Q16。実機で見て調整する）。
"""
from . import gaps as gapslib, model

MAX_DEPTH = 6  # これより深い区間は親（深さ 6）の行にまとめる（設計 7.1）
NOTABLE_MS = 1.0  # 「要注意」の目印: php_self がこの ms 以上（仮置き。Q16）
NOTABLE_RATIO = 0.05  # かつ PHP 全体のこの割合以上（仮置き。Q16）
TX_END_SLACK_MS = 0.3  # transaction 区間の終点より後ろに、この ms までの tx の印は区間内とみなす（仮置き。時計のずれを直す前の記録で、最後の COMMIT の印が終点より後に来る）
SLOW_TOP_N = 10  # 「遅い区間」表の件数
TOP_ROWS = model.TOP_N  # タイムラインの行数の上限（区間・呼び出しの合計。残す行の親は上限を超えても残す）


def is_notable(php_self, php_total):
    """要注意の目印（判定ではない）。php_self が 1 ms 以上、かつ PHP 全体の 5% 以上。"""
    return php_total > 0 and php_self >= NOTABLE_MS and php_self / php_total >= NOTABLE_RATIO


def _merge_union(intervals):
    out = []
    for s, e in sorted(intervals):
        if e <= s:
            continue
        if out and s <= out[-1][1]:
            out[-1][1] = max(out[-1][1], e)
        else:
            out.append([s, e])
    return out


def _subtract(a0, a1, union):
    """[a0, a1] から union（結合済みの区間の並び）を引いた残りの区間。"""
    pieces, cur = [], a0
    for s, e in union:
        if e <= cur:
            continue
        if s >= a1:
            break
        if s > cur:
            pieces.append((cur, s))
        cur = max(cur, e)
    if cur < a1:
        pieces.append((cur, a1))
    return pieces


def _tx_phases(trace, info, r0, r1):
    """transaction 区間ごとの BEGIN・COMMIT フェーズの ms（PHP だけの時間）。{区間の id: (begin_ms, commit_ms)}。
    tx の印を、それを含む最も深い transaction 区間に割り当て、次を満たす区間だけ別枠にする（満たさなければ別枠なし＝従来どおり）:
    begin と commit が 1 つ以上あり、rollback が無く、すべての begin の印がすべての commit の印より前にある。
    フェーズは「最初の印〜最後の印」で（印が BEGIN/COMMIT の完了後に発火するなら、最初の接続の往復は含まれず下限。発火順は未確認）、区間の中の呼び出し・子の区間の時間を除く（接続ごとの内訳は印に接続名が無いので出さない）。"""
    txs = [s for s in info.values() if s["kind"] == "transaction"]
    marks = {s["id"]: [] for s in txs}
    for t in trace.get("tx") or []:
        # 2 段で探す: まず許容なしで印を含む最も深い区間。無いときだけ終点の許容つき。
        # 許容を最初から使うと、内側が終わった直後の外側の commit の印や、終点の直後に始まる隣の区間の印を取り違える
        owner = None
        for slack in (0.0, TX_END_SLACK_MS):
            for s in txs:
                if s["start_ms"] <= t["at_ms"] <= s["end_ms"] + slack and (owner is None or s["depth"] > owner["depth"]):
                    owner = s
            if owner is not None:
                break
        if owner is not None:
            marks[owner["id"]].append(t)
    out = {}
    for s in txs:
        ev = [m["event"] for m in marks[s["id"]]]
        if "begin" not in ev or "commit" not in ev or "rollback" in ev:
            continue
        if max(i for i, e in enumerate(ev) if e == "begin") > min(i for i, e in enumerate(ev) if e == "commit"):
            continue
        cover = [(trace["calls"][i]["start_ms"], trace["calls"][i]["start_ms"] + trace["calls"][i]["ms"]) for i in s["calls"]]
        cover += [(info[k]["start_ms"], info[k]["end_ms"]) for k in s["children"]]
        union = _merge_union(cover)
        lo, hi = max(s["start_ms"], r0), min(s["end_ms"], r1)
        phase = []
        for name in ("begin", "commit"):
            at = [m["at_ms"] for m in marks[s["id"]] if m["event"] == name]
            a, b = max(min(at), lo), min(max(at), hi)
            phase.append(sum(y - x for x, y in _subtract(a, b, union)) if b > a else 0.0)
        out[s["id"]] = (phase[0], phase[1])
    return out


def compute(trace, gp=None):
    """区間の計算。available=False（schema 1・spans が空・response 区間が無い）なら他の値は空で、呼び出し側は従来の画像を描く。"""
    gp = gp if gp is not None else gapslib.compute(trace)
    spans = trace.get("spans") or []
    empty = {"available": False, "spans": [], "php_total": 0.0, "outside_ms": 0.0, "sum_php_self": 0.0,
             "inside_calls_ms": 0.0, "response_ms": 0.0, "sum_tx_phase_ms": 0.0, "outside_gp": gp}
    if trace.get("schema") != model.SCHEMA_SPANS or not spans or not gp["available"]:
        return empty
    eff = gp["call_eff"]
    r0, r1 = gp["r0"], gp["r1"]
    info = {}
    for sp in spans:
        info[sp["id"]] = dict(sp, end_ms=sp["start_ms"] + sp["ms"], children=[], calls=[], depth=1, eff_ms=0.0)
    for sp in spans:  # id 昇順＝親が先（model が検証済み）なので、深さは親の深さ＋1
        if sp["parent"] is not None:
            info[sp["parent"]]["children"].append(sp["id"])
            info[sp["id"]]["depth"] = info[sp["parent"]]["depth"] + 1
    unspanned = []
    for i, c in enumerate(trace["calls"]):
        if c.get("span") in info:
            info[c["span"]]["calls"].append(i)
            info[c["span"]]["eff_ms"] += eff[i]
        else:
            unspanned.append(i)
    for s in info.values():
        # response 区間 [r0, r1] で切った長さ（clip_ms）で self を求める。区間が response の前から始まる・後に終わると、
        # 切らない ms では「区間の外の時間」と二重に数えて恒等式が崩れるため。表示する ms は元の値のまま
        s["clip_ms"] = max(min(s["end_ms"], r1) - max(s["start_ms"], r0), 0.0)
    for s in info.values():
        s["self_ms"] = max(s["clip_ms"] - sum(info[k]["clip_ms"] for k in s["children"]), 0.0)
        # 負は丸め誤差の分（4.5.4）。span 付きの呼び出しが区間の [start, end] をはみ出す場合（時計の対の取り方による ±0.01 ms 程度）の
        # 区間の外の時間への影響も、同じく丸め誤差とみなして扱わない
        s["php_self"] = max(s["self_ms"] - s["eff_ms"], 0.0)
        s["begin_ms"] = s["commit_ms"] = 0.0
    # transaction 区間の BEGIN・COMMIT フェーズを php_self から別枠へ移す（php_self の合計を超えない）。
    # 別枠の合計を恒等式の項に足す: Σ php_self ＋ Σ（BEGIN＋COMMIT）＋ 区間の外 ＝ PHP 全体
    for sid, (b, c) in _tx_phases(trace, info, r0, r1).items():
        s = info[sid]
        b = min(b, s["php_self"])
        c = min(c, s["php_self"] - b)
        s["begin_ms"], s["commit_ms"] = b, c
        s["php_self"] -= b + c

    all_eff = sum(eff)
    php_total = max((r1 - r0) - all_eff, 0.0)
    tops = [s for s in info.values() if s["parent"] is None]
    top_union = _merge_union([(max(s["start_ms"], r0), min(s["end_ms"], r1)) for s in tops])
    covered = sum(e - s for s, e in top_union)
    # 区間の外の時間 ＝ response 区間 − 最上位の区間が占めた時間 − 区間の外の呼び出しの実効 ms
    outside = max((r1 - r0) - covered - sum(eff[i] for i in unspanned), 0.0)
    for s in info.values():
        s["ratio"] = s["php_self"] / php_total if php_total > 0 else None
        s["notable"] = is_notable(s["php_self"], php_total)
    return {
        "available": True, "spans": [info[sp["id"]] for sp in spans], "info": info, "unspanned": unspanned,
        "php_total": php_total, "outside_ms": outside, "sum_php_self": sum(s["php_self"] for s in info.values()),
        "sum_tx_phase_ms": sum(s["begin_ms"] + s["commit_ms"] for s in info.values()),
        "inside_calls_ms": all_eff, "response_ms": r1 - r0,
        "boot_ms": _sec(trace, "boot"), "routing_ms": gp["routing_ms"], "terminate_ms": gp["terminate_ms"],
        "outside_gp": outside_gp(gp, top_union, php_total, outside),
    }


def _sec(trace, kind):
    return sum(s["end_ms"] - s["start_ms"] for s in trace["sections"] if s["kind"] == kind)


def outside_gp(gp, union, php_total, outside_ms):
    """4.4 の隙間・応答作成から、最上位の区間に入る時間を引いて「区間の外」だけにした gp（gaps.compute と同じ形）。
    区間の中は測った値があるので、推定の行を出さない（設計 7.1）。"""
    gaps, micro_ms, micro_count = [], 0.0, 0
    for g in gp["gaps"]:
        for a, b in _subtract(g["start_ms"], g["end_ms"], union):
            if b - a < gapslib.TINY_MS:
                micro_ms += b - a
                micro_count += 1
            else:
                gaps.append(dict(g, start_ms=a, end_ms=b, ms=b - a))
    tails = []
    if gp["tail_ms"]:
        tails = [(a, b) for a, b in _subtract(gp["tail_start_ms"], gp["r1"], union) if b - a > 0]
    out = dict(gp)
    out.update({"gaps": gaps, "rows": gapslib._rows(gaps), "by_class": gapslib._by_class(gaps),
                "micro_ms": micro_ms, "micro_count": micro_count, "gap_ms": sum(g["ms"] for g in gaps),
                "tails": tails, "tail_ms": sum(b - a for a, b in tails) if gp["tail_ms"] is not None else None,
                "php_ms": outside_ms})
    return out


def _rows_from(sv, fold):
    """区間を開始順（深さ優先）の行にする。連続した同じラベル・同じ親の「葉」の区間は 1 行（×N）に束ねる。
    fold=True なら深さが MAX_DEPTH を超える区間は親の行にまとめる（行にしない。タイムライン用）。
    fold=False は全区間をそのまま（「遅い区間」表用）。葉だけ束ねるのは、子を持つ区間を束ねると入れ子が崩れるため。"""
    info = sv["info"]
    rows, row_of = [], {}

    def new_row(s, parent_row):
        r = {"kind": "span", "ids": [s["id"]], "members": [s], "depth": s["depth"], "label": s["label"],
             "ms": s["ms"], "self_ms": s["self_ms"], "php_self": s["php_self"], "calls": list(s["calls"]),
             "begin_ms": s["begin_ms"], "commit_ms": s["commit_ms"],
             "count": 1, "folded": 0, "parent_row": parent_row, "start_ms": s["start_ms"], "end_ms": s["end_ms"],
             "has_children": bool(s["children"])}
        rows.append(r)
        row_of[s["id"]] = len(rows) - 1
        return r

    def walk(top_ids):
        """明示スタックで深さ優先にたどる（鎖が深くても再帰の上限に当たらない。spans は最大 2000 件）。
        フレームは [兄弟の id の並び, 次の位置, 親の行, 直前に出した行（束ねる相手）]。"""
        stack = [[top_ids, 0, None, None]]
        while stack:
            fr = stack[-1]
            if fr[1] >= len(fr[0]):
                stack.pop()
                continue
            sid = fr[0][fr[1]]
            fr[1] += 1
            s = info[sid]
            parent_row, prev = fr[2], fr[3]
            if fold and s["depth"] > MAX_DEPTH:
                r = rows[parent_row]  # 深さ 6 の行へまとめる（ms は親が含むので足さない）
                r["self_ms"] += s["self_ms"]
                r["php_self"] += s["php_self"]
                r["begin_ms"] += s["begin_ms"]
                r["commit_ms"] += s["commit_ms"]
                r["calls"] += s["calls"]
                r["folded"] += 1
                stack.append([s["children"], 0, parent_row, None])
                continue
            if prev is not None and not s["children"] and not prev["has_children"] and prev["label"] == s["label"]:
                prev["ids"].append(sid)
                prev["members"].append(s)
                prev["count"] += 1
                prev["ms"] += s["ms"]
                prev["self_ms"] += s["self_ms"]
                prev["php_self"] += s["php_self"]
                prev["begin_ms"] += s["begin_ms"]
                prev["commit_ms"] += s["commit_ms"]
                prev["calls"] += s["calls"]
                prev["end_ms"] = max(prev["end_ms"], s["end_ms"])
                row_of[sid] = row_of[prev["ids"][0]]
                continue
            fr[3] = new_row(s, parent_row)
            stack.append([s["children"], 0, row_of[sid], None])

    tops = [s["id"] for s in sv["spans"] if s["parent"] is None]
    walk(tops)
    return rows


def slow_rows(sv, n=SLOW_TOP_N):
    """「遅い区間」表: php_self の降順の上位 n 件（php_self も BEGIN/COMMIT の別枠も 0 のものは出さない）。
    順位・目印は BEGIN/COMMIT を除いた php_self で決める（PHP のロジックと誤読させない）。php_self が 0 で別枠だけのものは最後に並べる。
    同値は開始順。ratio・notable は束ねた合計で付ける。"""
    rows = [r for r in _rows_from(sv, False) if r["php_self"] > 0 or r["begin_ms"] + r["commit_ms"] > 0]
    rows.sort(key=lambda r: (-r["php_self"], -(r["begin_ms"] + r["commit_ms"])))  # 安定ソート＝同値は開始順
    out = rows[:n]
    for r in out:
        r["ratio"] = r["php_self"] / sv["php_total"] if sv["php_total"] > 0 else None
        r["notable"] = is_notable(r["php_self"], sv["php_total"])
    return out


def timeline_rows(sv, trace):
    """入れ子のタイムラインの行（区間の行＋区間の外の呼び出しの行）。上位 TOP_ROWS 件に絞り、残す行の親は必ず残す。
    span を持つ呼び出しは行にせず、その区間の行に印として重ねる（calls）。戻り値: (行の並び, 残りの集計)。"""
    span_rows = _rows_from(sv, True)
    # 最上位の区間の塊と、区間の外の呼び出しの行を開始順に並べる（子は親の直後に続く）
    blocks, cur = [], None
    for i, r in enumerate(span_rows):
        if r["depth"] == 1:
            cur = [i]
            blocks.append((r["start_ms"], cur))
        else:
            cur.append(i)
    allcalls = [trace["calls"][i] for i in sv["unspanned"]]
    for g in model.group_calls(allcalls):
        blocks.append((g["start_ms"], g))
    blocks.sort(key=lambda b: b[0])  # 安定ソート
    rows, remap = [], {}
    for _, b in blocks:
        if isinstance(b, dict):
            rows.append({"kind": "call", "group": b, "ms": b["ms"], "parent_row": None, "depth": 0})
        else:
            for i in b:
                remap[i] = len(rows)
                rows.append(dict(span_rows[i]))
    for r in rows:
        if r["kind"] == "span" and r["parent_row"] is not None:
            r["parent_row"] = remap[r["parent_row"]]
    keep = select_rows(rows)
    kept = [rows[i] for i in sorted(keep)]
    omitted = [rows[i] for i in range(len(rows)) if i not in keep]
    rest = {"rows": len(omitted),
            "php_self_ms": sum(r["php_self"] for r in omitted if r["kind"] == "span"),
            "call_ms": sum(r["ms"] for r in omitted if r["kind"] == "call")}
    return kept, rest


def select_rows(rows, top=TOP_ROWS):
    """残す行の添字。ms の長い順の上位 top 件に、その祖先（parent_row をたどった行）を足す。
    親が消えると入れ子が崩れるので、祖先を足したぶん top を超えうる。"""
    keep = set(range(len(rows)))
    if len(rows) > top:
        ranked = sorted(range(len(rows)), key=lambda i: (-rows[i]["ms"], i))
        keep = set(ranked[:top])
        for i in list(keep):
            p = rows[i]["parent_row"]
            while p is not None and p not in keep:
                keep.add(p)
                p = rows[p]["parent_row"]
    return keep
