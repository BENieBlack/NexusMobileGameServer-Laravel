"""処理の流れの画像（SVG。標準ライブラリのみ。設計 7 節）。PNG 化は api-latency の lib/images.py（Chrome）。"""
import unicodedata

from . import gaps as gapslib, model, paths, spans as spanslib

paths.use_latency_lib()
from lib import stats as statslib  # noqa: E402
from lib import svg as svglib  # noqa: E402

W = 1100
MAX_H = 3000
C_SQL, C_REDIS, C_MASTER = "#2b7bba", "#e8872b", "#2ca02c"
C_GAP, C_TAIL = "#7f8790", "#cfd4d9"  # 処理（呼び出しの間）の帯＝灰、応答作成＝薄い灰（SQL 青・Redis 橙・マスター緑・api-latency の C_* と別）
C_SPAN, C_SPAN_SELF = "#d9c9ee", "#6a3d9a"  # 区間（schema 2）の帯＝薄い紫、その区間の PHP の自分の時間＝濃い紫
KIND_COLOR = {"sql": C_SQL, "redis": C_REDIS, "master_cache": C_MASTER, "gap": C_GAP, "span": C_SPAN_SELF}
KIND_NAME = {"sql": "SQL", "redis": "Redis", "master_cache": "マスター", "gap": "処理", "span": "区間"}
GAP_LABEL = "処理（呼び出しの間）"
CLASS_TOP_N = 10
SECTION_FILL = {"boot": "#f1eefb", "routing": "#fdf4dc", "response": "#e9f5ee", "terminate": "#efefef"}
SECTION_NAME = {"boot": "boot まで", "routing": "ルート決定", "response": "レスポンス作成", "terminate": "後処理"}
RESULT_TEXT = {"hit": "当たり", "miss": "外れ", "mixed": "当たり・外れ"}
# カード（幅 約 168 px・内側 約 148 px）の副題の上限。表示幅（半角 1・全角 2）で、11px の全角 ≒ 11 px / 半角 ≒ 5.5 px とみなす
CARD_SUB_MAX_UNITS = 25
CARD_SUBS = {
    "php": "boot 含む・呼び出し除く",
    "sql": "接続の合計時間",
    "other": "SQL・Redis 以外",
    "memory": "peak（確保量）",
}
NOTE = ("後処理（terminating）は応答の送信後に走るので、クライアントから見える時間ではありません。"
        "ms は記録（トレース）時の値で、記録のぶん遅くなります。api-latency の統計とは比べないでください。")
NOTE_GAP = ("「処理（呼び出しの間）」は PHP と未計測（BEGIN/COMMIT・遅延接続・記録のオーバーヘッドなど）の合計で、"
            "帰属先は次の呼び出しの呼び出し元からの推定です。")
NOTE_TX_PHASE = ("transaction 区間の BEGIN / COMMIT は、tx の印（最初〜最後の begin／commit）で分けた別枠で、接続の確立・BEGIN/COMMIT の往復を含み、"
                 "PHP のロジックではありません。php_self・順位・目印からは除いています。",
                 "別枠は下限です（最初の接続の BEGIN・最初の COMMIT の往復は含まれない可能性があります）。",
                 "ガントの濃い帯は別枠を含みます（表の php_self は別枠を除いた値）。")
NOTE_SPAN = ("区間（紫）の濃い帯は「その区間の PHP の自分の時間（php_self）」、薄い帯は子の区間・呼び出しの時間。",
             "「要注意」は php_self が 1 ms 以上かつ PHP 全体の 5% 以上の目印で、判定ではありません（閾値は仮置き）。")


TX_LABEL_CHAR_PX = 5.0  # 10px の半角 1 文字の幅（実機の描画は約 4.5 px。少し多めに見積もる）
TX_LABEL_GAP_PX = 4.0  # ラベルどうしの最小の間隔


def _tx_label_width(text):
    return _units(text) * TX_LABEL_CHAR_PX


def tx_labels(marks, to_x):
    """トランザクションの印のラベル [(x, text)]。線は印ごとに引くので、ここはラベルだけ。
    同じ種類の印が近接してラベルが重なるときは 1 つにまとめる（`tx begin ×7`。x は先頭の印）。
    種類が違う印のラベルが重なるときは、後のラベルを省略する（線は残る）。ただし rollback は優先し、重なる前のラベルを外して残す。
    右端ではみ出すラベルは、右端（W - 20）に収まるよう左へ寄せる。戻り値は [(x, text)]（x は文字の左端）。
    まとめると ×N で幅が増えるので、重ならなくなるまで繰り返す。"""
    clusters = []  # [event, x（先頭の印）, 件数]
    for t in marks:
        clusters.append([t["event"], to_x(t["at_ms"]), 1])

    def text(c):
        return "tx %s" % c[0] + (" ×%d" % c[2] if c[2] > 1 else "")

    changed = True
    while changed:
        changed = False
        merged = []
        for c in clusters:
            prev = merged[-1] if merged else None
            if prev is not None and prev[0] == c[0] and c[1] < prev[1] + _tx_label_width(text(prev)) + TX_LABEL_GAP_PX:
                prev[2] += c[2]
                changed = True
            else:
                merged.append(list(c))
        clusters = merged
    out = []  # [(x, text, event)]
    for c in clusters:
        w = _tx_label_width(text(c))
        x = min(c[1] + 3, W - 20 - w)
        # 重なる前のラベルは、新しいのが rollback で前が rollback でないときだけ外す。外せなければ新しいほうを省く
        while out and x < out[-1][0] + _tx_label_width(out[-1][1]) + TX_LABEL_GAP_PX and c[0] == "rollback" and out[-1][2] != "rollback":
            out.pop()
        if out and x < out[-1][0] + _tx_label_width(out[-1][1]) + TX_LABEL_GAP_PX:
            continue
        out.append((x, text(c), c[0]))
    return [(x, t) for x, t, _ in out]


def _units(s):
    return sum(2 if unicodedata.east_asian_width(c) in "WF" else 1 for c in s)


def fit(s, max_units, keep_tail=False):
    """表示幅（半角 1・全角 2）に収める。keep_tail は先頭を … で省く（ファイルパス向け）。"""
    if _units(s) <= max_units:
        return s
    out = ""
    seq = reversed(s) if keep_tail else s
    for ch in seq:
        if _units(out) + _units(ch) > max_units - 1:
            break
        out = ch + out if keep_tail else out + ch
    return "…" + out if keep_tail else out + "…"


def _f(v):
    return "%.1f" % v


def _rect(x, y, w, h, fill, extra=""):
    return '<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" fill="%s"%s/>\n' % (x, y, w, h, fill, extra)


def _line(x1, y1, x2, y2, stroke, width=1, dash=None):
    d = ' stroke-dasharray="%s"' % dash if dash else ""
    return '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="%s"%s/>\n' % (x1, y1, x2, y2, stroke, width, d)


def _card(x, y, w, title, big, sub):
    return (_rect(x, y, w, 70, "#f6f8fa", ' stroke="#d0d7de" rx="6"')
            + svglib.text(x + 10, y + 20, title, 11, fill="#666")
            + svglib.text(x + 10, y + 46, big, 20, weight="bold")
            + svglib.text(x + 10, y + 62, fit(sub, CARD_SUB_MAX_UNITS), 11, fill="#666"))


def _group_label(g):
    s = g["label"]
    if g["count"] > 1:
        s += " ×%d" % g["count"]
    return s


def _result_text(g):
    t = RESULT_TEXT.get(g["result"], "-")
    if g["count"] > 1 and g["result"] in ("mixed", "miss") and g["misses"]:
        t = "外れ %d" % g["misses"]
    return t


def _row_label(g):
    if g["kind"] == "gap":
        return "%s %s" % (GAP_LABEL, g["class"])
    return g["label"]


def _table_rows(groups, gp):
    """呼び出しの行と「処理（呼び出しの間）」の行を合わせ、時間の長い上位 30 件と残り。"""
    _, by_ms, rest = model.top_groups(list(groups) + list(gp["rows"]))
    return by_ms, rest


def _class_table(body, y, gp):
    """呼び出し元別の合計（クラス・自分の時間・含む時間・処理全体に占める比率）。上位 10 件。"""
    body.append(svglib.text(20, y + 10, "呼び出し元別の合計（%s・推定。上位 %d 件）" % (GAP_LABEL, CLASS_TOP_N), 14, weight="bold"))
    y += 18
    body.append(_rect(20, y, W - 40, 22, "#eef1f4"))
    for x, label, anchor in ((26, "クラス", "start"), (560, "自分の時間 ms", "end"), (700, "含む時間 ms", "end"), (800, "比率", "end")):
        body.append(svglib.text(x, y + 15, label, 11, anchor, "#444", "bold"))
    y += 22
    total = gp["php_ms"]
    for a in gp["by_class"][:CLASS_TOP_N]:
        body.append(svglib.text(26, y + 14, fit(a["class"], 80), 11))
        body.append(svglib.text(560, y + 14, _f(a["self_ms"]), 11, "end"))
        body.append(svglib.text(700, y + 14, _f(a["incl_ms"]), 11, "end"))
        body.append(svglib.text(800, y + 14, "%.0f%%" % (100.0 * a["self_ms"] / total) if total > 0 else "-", 11, "end"))
        body.append(_line(20, y + 20, W - 20, y + 20, "#eee"))
        y += 22
    body.append(svglib.text(20, y + 14, "含む時間は stack（3 フレームまで）の上位のクラスにも積み上げた値で、合計は 100% を超える。比率は自分の時間 ÷ 処理全体（PHP＋未計測）。",
                            10, fill="#777"))
    return y + 22


def _slow_table(body, y, sv):
    """「遅い区間」表（schema 2）。PHP の自分の時間（php_self）の降順の上位 10 件。self は呼び出し（IO）込みの値。"""
    body.append(svglib.text(20, y, "遅い区間（PHP の自分の時間の降順。上位 %d 件）" % spanslib.SLOW_TOP_N, 14, weight="bold"))
    y += 8
    body.append(_rect(20, y, W - 40, 22, "#eef1f4"))
    rows = spanslib.slow_rows(sv)
    # BEGIN / COMMIT の列は、別枠がある行が 1 件でもあるときだけ（無いときは旧幅のラベルのまま）
    has_phase = any(r["begin_ms"] + r["commit_ms"] > 0 for r in rows)
    cols = [(26, "区間（ラベル）", "start")] + ([(440, "BEGIN/COMMIT", "start")] if has_phase else []) + [
        (620, "php_self ms", "end"), (780, "self ms（IO 込み）", "end"), (860, "比率", "end"), (890, "目印", "start")]
    for x, label, anchor in cols:
        body.append(svglib.text(x, y + 15, label, 11, anchor, "#444", "bold"))
    y += 22
    for r in rows:
        label = r["label"] + (" ×%d" % r["count"] if r["count"] > 1 else "")
        body.append(svglib.text(26, y + 14, fit(label, 70 if has_phase else 90), 11))
        if r["begin_ms"] + r["commit_ms"] > 0:  # transaction 区間の BEGIN・COMMIT フェーズ（PHP のロジックではないので php_self と別に出す）
            body.append(svglib.text(440, y + 14, "%s / %s" % (_f(r["begin_ms"]), _f(r["commit_ms"])), 11, fill="#7b4fa0"))
        body.append(svglib.text(620, y + 14, _f(r["php_self"]), 11, "end"))
        body.append(svglib.text(780, y + 14, _f(r["self_ms"]), 11, "end"))
        body.append(svglib.text(860, y + 14, "%.0f%%" % (100.0 * r["ratio"]) if r["ratio"] is not None else "-", 11, "end"))
        if r["notable"]:
            body.append(svglib.text(890, y + 14, "要注意", 11, fill=svglib.C_ERR, weight="bold"))
        body.append(_line(20, y + 20, W - 20, y + 20, "#eee"))
        y += 22
    if not rows:
        body.append(svglib.text(26, y + 14, "PHP の自分の時間がある区間はありません", 11, fill="#666"))
        y += 22
    body.append(svglib.text(20, y + 14, "比率は php_self ÷ PHP 全体（response 区間 − 呼び出しの実効 ms。boot・routing・terminate は含まない）。目印は判定ではありません。",
                            10, fill="#777"))
    if sv["sum_tx_phase_ms"] > 0:
        y += 14
        for note in NOTE_TX_PHASE:
            body.append(svglib.text(20, y + 14, note, 10, fill="#777"))
            y += 14
        y -= 14
    return y + 28


def _span_bands(row, sv, trace, gx_t):
    """区間の行の帯（SVG の部品の並び）。薄い帯の上に、子の区間・呼び出しの時間を除いた残り（＝その区間の PHP の自分の時間）を濃く塗る。"""
    info = sv["info"]
    cover = [(trace["calls"][i]["start_ms"], trace["calls"][i]["start_ms"] + trace["calls"][i]["ms"]) for i in row["calls"]]
    for m in row["members"]:
        # 深さ上限でまとめた子孫は引かない（その PHP の時間も、この行の濃い帯に含める）
        cover += [(info[k]["start_ms"], info[k]["end_ms"]) for k in m["children"] if info[k]["depth"] <= spanslib.MAX_DEPTH]
    union = spanslib._merge_union(cover)
    out = []
    for m in row["members"]:
        xa, xb = gx_t(m["start_ms"]), gx_t(m["end_ms"])
        out.append((xa, max(xb - xa, 1.5), C_SPAN))
        for a, b in spanslib._subtract(m["start_ms"], m["end_ms"], union):
            out.append((gx_t(a), max(gx_t(b) - gx_t(a), 1.0), C_SPAN_SELF))
    return out


def _draw_span_rows(body, ry, rows, rest, sv, trace, gx_t, lx, row_h):
    """入れ子のタイムライン（schema 2）の行。区間はインデント、span を持つ呼び出しは区間の行に印を重ねる。"""
    for r in rows:
        if r["kind"] == "call":
            g = r["group"]
            label = "%s %s" % (KIND_NAME[g["kind"]], _group_label(g))
            body.append(svglib.text(lx, ry + 14, fit(label, 60), 11))
            xa = gx_t(g["start_ms"])
            wbar = max(gx_t(g["end_ms"]) - xa, 2.5)
            body.append(_rect(xa, ry + 4, wbar, 12, KIND_COLOR[g["kind"]], ' opacity="0.9"'))
            if g["count"] > 1:
                body.append(svglib.text(min(xa + wbar + 4, W - 60), ry + 14, "×%d" % g["count"], 10, fill=KIND_COLOR[g["kind"]], weight="bold"))
        else:
            indent = 12 * (r["depth"] - 1)
            label = r["label"] + (" ×%d" % r["count"] if r["count"] > 1 else "") + (" ＋子孫 %d" % r["folded"] if r["folded"] else "")
            body.append(svglib.text(lx + indent, ry + 14, fit(label, 58 - indent // 6), 11, fill="#4a2a70"))
            for xa, w, color in _span_bands(r, sv, trace, gx_t):
                body.append(_rect(xa, ry + 4, w, 12, color))
            for i in r["calls"]:
                c = trace["calls"][i]
                xa = gx_t(c["start_ms"])
                body.append(_rect(xa, ry + 2, max(gx_t(c["start_ms"] + c["ms"]) - xa, 2.0), 16, KIND_COLOR[c["kind"]], ' opacity="0.9"'))
            if r["count"] > 1:
                xe = gx_t(r["end_ms"])
                body.append(svglib.text(min(xe + 4, W - 60), ry + 14, "×%d" % r["count"], 10, fill=C_SPAN_SELF, weight="bold"))
        ry += row_h
    if rest["rows"]:
        body.append(svglib.text(lx, ry + 14, "残り %d 行（区間の PHP の自分の時間 %s ms・呼び出し %s ms）"
                                % (rest["rows"], _f(rest["php_self_ms"]), _f(rest["call_ms"])), 11, fill="#666"))
        ry += row_h
    return ry


def trace_svg(doc, latency=None):
    """doc: load_trace_json 済みの dict。latency: api-latency の {"verdict","warn_ms","slow_ms","mean"}（--from-result のとき）。"""
    traces = doc["traces"]
    rep = traces[doc["representative"]]
    totals = [t["total_ms"] for t in traces]
    st = statslib.summarize(totals, 0)
    avg = model.average_metrics(traces)
    groups = model.group_calls(rep["calls"])
    by_time, _, call_rest = model.top_groups(groups)
    gp = gapslib.compute(rep)
    sv = spanslib.compute(rep, gp)  # schema 2 で区間があるときだけ available。無ければ従来の画像（4.4 の隙間）のまま
    spanned = sv["available"]
    if spanned:
        gp = sv["outside_gp"]  # 「処理（呼び出しの間）」の行は区間の外の時間だけ（設計 7.1）
        tl_rows, tl_rest = spanslib.timeline_rows(sv, rep)
    by_ms, rest = _table_rows(groups, gp)

    out = []
    y = 28
    body = [svglib.text(20, y, "%s  %s %s" % (doc["name"], doc["method"], doc["path"]), 18, weight="bold"),
            svglib.text(W - 20, y, "トレース %d 回（代表は %d 回目）" % (doc["runs"], doc["representative"] + 1), 13, "end", "#555")]
    y += 26
    line = "合計（トレース時）平均 %s / 中央値 %s / p95 %s ms" % (_f(st["mean"]), _f(st["median"]), _f(st["p95"]))
    if latency and latency.get("verdict"):
        line += "    api-latency の判定: %s" % latency["verdict"]
    body.append(svglib.text(20, y, line, 13))
    y += 14
    warn, slow = (latency or {}).get("warn_ms"), (latency or {}).get("slow_ms")
    if isinstance(warn, (int, float)) and isinstance(slow, (int, float)):
        vmax = max(slow * 1.15, st["mean"] * 1.1)
        x0, pw = 20, W - 40
        sx = lambda v: x0 + pw * v / vmax  # noqa: E731
        body.append(_rect(x0, y + 6, pw, 14, "#f0f0f0"))
        body.append(_rect(x0, y + 6, max(sx(st["mean"]) - x0, 1), 14, svglib.C_MEAN))
        for v, color, label in ((warn, svglib.C_WARN, "警告線"), (slow, svglib.C_SLOW, "遅い線")):
            body.append(_line(sx(v), y + 2, sx(v), y + 24, color, 2, "5 3"))
            body.append(svglib.text(sx(v) + 4, y + 36, "%s %g ms" % (label, v), 11, fill=color))
        body.append(svglib.text(x0 + 4, y + 36, "平均 %s ms（api-latency の線を重ねた目安。トレース時は遅い）" % _f(st["mean"]), 11, fill="#555"))
        y += 46
    else:
        y += 6
    y += 8

    # カード
    cw = (W - 40 - 5 * 10) / 6.0
    s, r, m = avg["sql"], avg["redis"], avg["master"]
    cards = [
        ("処理（PHP＋未計測）平均", "%s ms" % _f(avg["php_ms"]), CARD_SUBS["php"]),
        ("SQL（平均）", "%.0f 本 %s ms" % (s["count"], _f(s["ms"])), CARD_SUBS["sql"]),
        ("Redis（平均）", "%.0f 回 %s ms" % (r["count"], _f(r["ms"])), "外れ %.0f" % r["misses"]),
        ("キャッシュ・マスター", "%.0f 回 %s ms" % (m["count"], _f(m["ms"])), "外れ %.0f" % m["misses"]),
        ("boot 後のその他", "%s ms" % _f(avg["other_ms"]), CARD_SUBS["other"]),
        ("メモリ最大", "%.0f MB" % (avg["memory_peak_bytes"] / 1048576.0), CARD_SUBS["memory"]),
    ]
    for i, c in enumerate(cards):
        body.append(_card(20 + i * (cw + 10), y, cw, *c))
    y += 70 + 16
    if spanned:
        body.append(svglib.text(20, y, "PHP 全体 %s ms（response %s − 呼び出しの実効 %s）＝ 区間の PHP の自分の時間 %s%s ＋ 区間の外 %s ms（代表の 1 回）"
                                % (_f(sv["php_total"]), _f(sv["response_ms"]), _f(sv["inside_calls_ms"]), _f(sv["sum_php_self"]),
                                   " ＋ BEGIN/COMMIT 別枠 %s" % _f(sv["sum_tx_phase_ms"]) if sv["sum_tx_phase_ms"] > 0 else "", _f(sv["outside_ms"])),
                                11, fill="#555"))
        y += 14
        body.append(svglib.text(20, y, "PHP 全体に含めない: boot まで %s ms ／ ルート決定 %s ms ／ 後処理 %s ms" % (
            _f(sv["boot_ms"]), _f(sv["routing_ms"]), _f(sv["terminate_ms"])), 11, fill="#555"))
        y += 6
    elif gp["available"]:
        parts = ["隙間（帰属）%s ms" % _f(gp["gap_ms"])]
        if gp["micro_count"]:
            parts.append("微小 %s ms" % _f(gp["micro_ms"]))
        parts.append("応答作成 %s ms" % (_f(gp["tail_ms"]) if gp["tail_ms"] is not None else "求められません"))
        parts += ["ルート決定 %s ms" % _f(gp["routing_ms"]), "後処理 %s ms" % _f(gp["terminate_ms"])]
        body.append(svglib.text(20, y, "処理（PHP＋未計測）の内訳（代表の 1 回）: " + " ／ ".join(parts), 11, fill="#555"))
        y += 6
        if gp["warning"]:
            y += 14
            body.append(svglib.text(20, y, "警告: " + gp["warning"], 11, fill=svglib.C_ERR))
    y += 22

    # ガント
    tmax = max([rep["total_with_terminate_ms"], rep["total_ms"]] + [sec["end_ms"] for sec in rep["sections"]]
               + [g["end_ms"] for g in by_time] + [sp["end_ms"] for sp in (sv["spans"] if spanned else [])] + [1.0])
    lx, gx, gw = 20, 380, W - 380 - 30
    gx_t = lambda t: gx + gw * t / tmax  # noqa: E731
    body.append(svglib.text(20, y, "処理の流れ（代表の 1 回。薄い背景は区間）", 14, weight="bold"))
    y += 12
    gtop = y
    row_h = 20
    nrows = (1 if gp["available"] else 0) + len(by_time) + (1 if (call_rest["groups"] or not by_time) else 0)
    if spanned:
        nrows = 1 + len(tl_rows) + (1 if tl_rest["rows"] else 0)
    gbottom = gtop + 22 + row_h * max(nrows, 1) + (18 if rep["tx"] else 4)
    for sec in rep["sections"]:
        xa, xb = gx_t(sec["start_ms"]), gx_t(sec["end_ms"])
        if xb - xa > 0:
            body.append(_rect(xa, gtop, xb - xa, gbottom - gtop, SECTION_FILL[sec["kind"]]))
            if xb - xa > 40:
                body.append(svglib.text((xa + xb) / 2, gtop + 14, SECTION_NAME[sec["kind"]], 10, "middle", "#666"))
    # 目盛り
    for k in range(5):
        t = tmax * k / 4
        body.append(_line(gx_t(t), gtop + 18, gx_t(t), gbottom, "#d8d8d8"))
        body.append(svglib.text(gx_t(t), gbottom + 13, "%.0f ms" % t, 10, "middle", "#666"))
    ry = gtop + 22
    if gp["available"]:
        body.append(svglib.text(lx, ry + 14, ("%s 区間の外のみ（推定）" if spanned else "%s（推定）") % GAP_LABEL, 11))
        for g in gp["gaps"]:
            xa = gx_t(g["start_ms"])
            body.append(_rect(xa, ry + 4, max(gx_t(g["end_ms"]) - xa, 1.5), 12, C_GAP, ' opacity="0.9"'))
        # 応答作成の帯。schema 2 では区間の外に残った部分だけ（複数に割れることがある）
        for ta, tb in (gp["tails"] if spanned else ([(gp["tail_start_ms"], gp["r1"])] if gp["tail_ms"] else [])):
            xa, xb = gx_t(ta), gx_t(tb)
            body.append(_rect(xa, ry + 4, max(xb - xa, 1.5), 12, C_TAIL, ' stroke="%s" stroke-width="0.5"' % C_GAP))
            if xb - xa > 50:
                body.append(svglib.text((xa + xb) / 2, ry + 14, "応答作成", 9, "middle", "#444"))
        ry += row_h
    if spanned:
        ry = _draw_span_rows(body, ry, tl_rows, tl_rest, sv, rep, gx_t, lx, row_h)
    for g in ([] if spanned else by_time):
        color = KIND_COLOR[g["kind"]]
        label = "%s %s" % (KIND_NAME[g["kind"]], _group_label(g))
        if g["kind"] == "master_cache" and g["result"]:
            label += "（%s）" % RESULT_TEXT[g["result"]]
        body.append(svglib.text(lx, ry + 14, fit(label, 60), 11))
        xa = gx_t(g["start_ms"])
        wbar = max(gx_t(g["end_ms"]) - xa, 2.5)
        body.append(_rect(xa, ry + 4, wbar, 12, color, ' opacity="0.9"'))
        if g["count"] > 1:
            body.append(svglib.text(min(xa + wbar + 4, W - 60), ry + 14, "×%d" % g["count"], 10, fill=color, weight="bold"))
        ry += row_h
    if not spanned and not by_time and not rep["truncated"]:
        body.append(svglib.text(lx, ry + 14, "呼び出しの記録なし（SQL・Redis・マスターのキャッシュの呼び出しが 0 件）", 11, fill="#666"))
        ry += row_h
    if call_rest["groups"] and not spanned:
        body.append(svglib.text(lx, ry + 14, "残り %d 件（合計 %s ms）" % (call_rest["count"], _f(call_rest["ms"])), 11, fill="#666"))
        ry += row_h
    for t in rep["tx"]:
        xx = gx_t(t["at_ms"])
        body.append(_line(xx, gtop + 18, xx, gbottom, "#7b4fa0", 1.5, "4 3"))
        if not spanned:  # schema 1 の画像は変えない（印ごとに線→ラベルの順。近接しても従来どおり）
            body.append(svglib.text(xx + 3, gbottom - 3, "tx %s" % t["event"], 10, fill="#7b4fa0"))
    if spanned:  # schema 2: 線は全部残し、ラベルは近接する同じ種類をまとめる（重ならないように。tx_labels）
        for lx_, label in tx_labels(rep["tx"], gx_t):
            body.append(svglib.text(lx_, gbottom - 3, label, 10, fill="#7b4fa0"))
    # 凡例
    lgx = W - 20
    for kind in (("gap", "master_cache", "redis", "sql", "span") if spanned else ("gap", "master_cache", "redis", "sql")):
        name = KIND_NAME[kind]
        lgx -= 14 + 6 * _units(name) + 14
        body.append(_rect(lgx, gtop - 22, 12, 12, KIND_COLOR[kind]))
        body.append(svglib.text(lgx + 16, gtop - 12, name, 11))
    y = gbottom + 30

    # 表（schema 2 では先頭に「遅い区間」）
    if spanned:
        y = _slow_table(body, y, sv) + 8
    body.append(svglib.text(20, y, "呼び出しの一覧（時間の長い順%s）" % (("。上位 %d 件" % model.TOP_N) if rest["groups"] else ""), 14, weight="bold"))
    y += 8
    body.append(_rect(20, y, W - 40, 22, "#eef1f4"))
    for x, label, anchor in ((26, "種類", "start"), (76, "文／キーの形（呼び出し元 ← 階層は下の行）", "start"),
                             (830, "回数", "end"), (905, "ms", "end"), (925, "結果", "start"), (1000, "接続", "start")):
        body.append(svglib.text(x, y + 15, label, 11, anchor, "#444", "bold"))
    y += 22
    for g in by_ms:
        body.append(_rect(26, y + 5, 10, 10, KIND_COLOR[g["kind"]]))
        body.append(svglib.text(42, y + 14, KIND_NAME[g["kind"]], 11))
        body.append(svglib.text(96, y + 14, fit(_row_label(g), 118), 11))
        body.append(svglib.text(830, y + 14, str(g["count"]), 11, "end"))
        body.append(svglib.text(905, y + 14, _f(g["ms"]), 11, "end"))
        body.append(svglib.text(925, y + 14, "推定" if g["kind"] == "gap" else _result_text(g), 11))
        body.append(svglib.text(1000, y + 14, g["connection"] or "-", 11))
        where = " ← ".join([g["caller"] or "（%s）" % gapslib.UNKNOWN] + list(g["stack"]))
        body.append(svglib.text(96, y + 28, fit(where, 150, keep_tail=False), 10, fill="#777"))
        body.append(_line(20, y + 34, W - 20, y + 34, "#eee"))
        y += 36
    if rest["groups"]:
        body.append(svglib.text(96, y + 14, "残り %d 件（%d 行）の合計 %s ms は省略" % (rest["count"], rest["groups"], _f(rest["ms"])), 11, fill="#666"))
        y += 24
    if rep["truncated"]:
        body.append(svglib.text(20, y + 14, "記録が上限に達したので、後ろの呼び出しは含まれません（truncated）", 11, fill=svglib.C_ERR))
        y += 22
    if gp["available"] and gp["by_class"]:
        y = _class_table(body, y + 8, gp)
    y += 6
    body.append(svglib.text(20, y + 10, NOTE, 11, fill="#666"))
    if gp["available"]:
        y += 16
        body.append(svglib.text(20, y + 10, NOTE_GAP, 11, fill="#666"))
    if spanned:
        y += 16
        body.append(svglib.text(20, y + 10, NOTE_SPAN[0], 11, fill="#666"))
        y += 16
        body.append(svglib.text(20, y + 10, NOTE_SPAN[1], 11, fill="#666"))
    h = min(int(y + 30), MAX_H)

    out.append(svglib.head(W, h))
    out.extend(body)
    out.append("</svg>\n")
    return "".join(out)
