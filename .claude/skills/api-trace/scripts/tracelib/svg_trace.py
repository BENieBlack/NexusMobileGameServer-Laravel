"""処理の流れの画像（SVG。標準ライブラリのみ。設計 7 節）。PNG 化は api-latency の lib/images.py（Chrome）。"""
import unicodedata

from . import gaps as gapslib, model, paths

paths.use_latency_lib()
from lib import stats as statslib  # noqa: E402
from lib import svg as svglib  # noqa: E402

W = 1100
MAX_H = 3000
C_SQL, C_REDIS, C_MASTER = "#2b7bba", "#e8872b", "#2ca02c"
C_GAP, C_TAIL = "#7f8790", "#cfd4d9"  # 処理（呼び出しの間）の帯＝灰、応答作成＝薄い灰（SQL 青・Redis 橙・マスター緑・api-latency の C_* と別）
KIND_COLOR = {"sql": C_SQL, "redis": C_REDIS, "master_cache": C_MASTER, "gap": C_GAP}
KIND_NAME = {"sql": "SQL", "redis": "Redis", "master_cache": "マスター", "gap": "処理"}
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
    if gp["available"]:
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
               + [g["end_ms"] for g in by_time] + [1.0])
    lx, gx, gw = 20, 380, W - 380 - 30
    gx_t = lambda t: gx + gw * t / tmax  # noqa: E731
    body.append(svglib.text(20, y, "処理の流れ（代表の 1 回。薄い背景は区間）", 14, weight="bold"))
    y += 12
    gtop = y
    row_h = 20
    nrows = (1 if gp["available"] else 0) + len(by_time) + (1 if (call_rest["groups"] or not by_time) else 0)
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
        body.append(svglib.text(lx, ry + 14, "%s（推定）" % GAP_LABEL, 11))
        for g in gp["gaps"]:
            xa = gx_t(g["start_ms"])
            body.append(_rect(xa, ry + 4, max(gx_t(g["end_ms"]) - xa, 1.5), 12, C_GAP, ' opacity="0.9"'))
        if gp["tail_ms"]:
            xa = gx_t(gp["tail_start_ms"])
            body.append(_rect(xa, ry + 4, max(gx_t(gp["r1"]) - xa, 1.5), 12, C_TAIL, ' stroke="%s" stroke-width="0.5"' % C_GAP))
            if gx_t(gp["r1"]) - xa > 50:
                body.append(svglib.text((xa + gx_t(gp["r1"])) / 2, ry + 14, "応答作成", 9, "middle", "#444"))
        ry += row_h
    for g in by_time:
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
    if not by_time and not rep["truncated"]:
        body.append(svglib.text(lx, ry + 14, "呼び出しの記録なし（SQL・Redis・マスターのキャッシュの呼び出しが 0 件）", 11, fill="#666"))
        ry += row_h
    if call_rest["groups"]:
        body.append(svglib.text(lx, ry + 14, "残り %d 件（合計 %s ms）" % (call_rest["count"], _f(call_rest["ms"])), 11, fill="#666"))
        ry += row_h
    for t in rep["tx"]:
        xx = gx_t(t["at_ms"])
        body.append(_line(xx, gtop + 18, xx, gbottom, "#7b4fa0", 1.5, "4 3"))
        body.append(svglib.text(xx + 3, gbottom - 3, "tx %s" % t["event"], 10, fill="#7b4fa0"))
    # 凡例
    lgx = W - 20
    for kind in ("gap", "master_cache", "redis", "sql"):
        name = KIND_NAME[kind]
        lgx -= 14 + 6 * _units(name) + 14
        body.append(_rect(lgx, gtop - 22, 12, 12, KIND_COLOR[kind]))
        body.append(svglib.text(lgx + 16, gtop - 12, name, 11))
    y = gbottom + 30

    # 表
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
    h = min(int(y + 30), MAX_H)

    out.append(svglib.head(W, h))
    out.extend(body)
    out.append("</svg>\n")
    return "".join(out)
