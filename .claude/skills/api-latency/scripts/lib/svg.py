"""SVG 生成（標準ライブラリのみ）。日本語フォントはブラウザ任せ（sans-serif 系のフォールバック）。"""
import re
from xml.sax.saxutils import escape

FONT = "'Hiragino Sans','Noto Sans CJK JP','Noto Sans JP','Yu Gothic',Meiryo,'Helvetica Neue',Arial,sans-serif"
C_MEAN, C_MEDIAN, C_P95 = "#6baed6", "#2171b5", "#e6550d"
C_WARN, C_SLOW, C_ERR = "#f0a030", "#d62728", "#d62728"


def slug(name):
    """ファイル名用。英数字以外をハイフンにまとめる。空なら 'api'。"""
    s = re.sub(r"[^a-z0-9]+", "-", name.lower()).strip("-")
    return s or "api"


def _fmt(v):
    return "-" if v is None else "%.1f" % v


def head(w, h):
    return ('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" '
            'font-family="%s">\n<rect width="100%%" height="100%%" fill="#ffffff"/>\n' % (w, h, w, h, FONT))


def text(x, y, s, size=13, anchor="start", fill="#222", weight="normal"):
    return '<text x="%.1f" y="%.1f" font-size="%d" text-anchor="%s" fill="%s" font-weight="%s">%s</text>\n' % (
        x, y, size, anchor, fill, weight, escape(s))


# 旧名（互換）。api-trace は head / text を使う。
_head = head
_text = text


def summary_svg(apis, warn_ms, slow_ms, title="API 応答時間（ミリ秒）"):
    """apis: [{"name", "stats": {...}}]。全 API の平均・中央値・p95 の横棒グラフ。"""
    left, right, top = 230, 90, 80
    w = 980
    row_h = 66
    h = top + row_h * max(len(apis), 1) + 40
    vals = [warn_ms, slow_ms]
    for a in apis:
        for k in ("mean", "median", "p95"):
            if a["stats"].get(k) is not None:
                vals.append(a["stats"][k])
    vmax = max(vals) * 1.1
    pw = w - left - right

    def sx(v):
        return left + pw * v / vmax

    out = [head(w, h), text(20, 30, title, 18, weight="bold")]
    lx = 20
    for label, color in (("平均", C_MEAN), ("中央値", C_MEDIAN), ("p95", C_P95)):
        out.append('<rect x="%d" y="44" width="14" height="14" fill="%s"/>\n' % (lx, color))
        out.append(text(lx + 20, 56, label))
        lx += 90
    out.append(text(lx + 10, 56, "警告線 %g ms" % warn_ms, fill=C_WARN))
    out.append(text(lx + 160, 56, "遅い線 %g ms" % slow_ms, fill=C_SLOW))
    for i, a in enumerate(apis):
        y0 = top + i * row_h
        out.append(text(left - 10, y0 + 30, a["name"], 13, "end"))
        st = a["stats"]
        if st.get("p95") is None:
            out.append(text(left + 6, y0 + 30, "計測不可（全てエラー）", fill=C_ERR))
            continue
        for j, (k, color) in enumerate((("mean", C_MEAN), ("median", C_MEDIAN), ("p95", C_P95))):
            v = st[k]
            y = y0 + 8 + j * 16
            out.append('<rect x="%d" y="%d" width="%.1f" height="13" fill="%s"/>\n' % (left, y, max(sx(v) - left, 1), color))
            out.append(text(sx(v) + 5, y + 11, _fmt(v), 11))
        if a.get("flags"):
            out.append(text(w - 20, y0 + 30, a["flags"], 13, "end", C_ERR))
    for v, color in ((warn_ms, C_WARN), (slow_ms, C_SLOW)):
        out.append('<line x1="%.1f" y1="%d" x2="%.1f" y2="%d" stroke="%s" stroke-width="2" stroke-dasharray="6 4"/>\n'
                   % (sx(v), top - 8, sx(v), h - 30, color))
    out.append('<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="#888"/>\n' % (left, top - 8, left, h - 30))
    out.append("</svg>\n")
    return "".join(out)


def api_svg(api, warn_ms, slow_ms):
    """1 API の 1 回ごとの時間の推移。api: {"name","method","path","measurements":[{"ms","ok"}],"stats","verdict"}"""
    w, h = 980, 440
    left, right, top, bottom = 70, 30, 110, 50
    pw, ph = w - left - right, h - top - bottom
    ms_list = api["measurements"]
    st = api["stats"]
    oks = [m["ms"] for m in ms_list if m["ok"]]
    vmax = max(oks + [st["p95"] or 0, 1.0]) * 1.15
    n = max(len(ms_list), 1)

    def px(i):
        return left + (pw * (i + 0.5) / n)

    def py(v):
        return top + ph - ph * v / vmax

    out = [head(w, h)]
    out.append(text(20, 28, "%s  %s %s" % (api["name"], api["method"], api["path"]), 17, weight="bold"))
    line = ("平均 %s / 中央値 %s / p95 %s / 最大 %s / 最小 %s ms    エラー %d 件    判定: %s"
            % (_fmt(st["mean"]), _fmt(st["median"]), _fmt(st["p95"]), _fmt(st["max"]), _fmt(st["min"]),
               st["errors"], api["verdict"]))
    out.append(text(20, 54, line, 13))
    out.append(text(20, 76, "測定 %d 回（ウォームアップ除く）。赤い × はエラー（時間の統計には含めない）" % len(ms_list), 12, fill="#666"))
    # 軸と目盛り
    for k in range(5):
        v = vmax * k / 4
        y = py(v)
        out.append('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="#e5e5e5"/>\n' % (left, y, left + pw, y))
        out.append(text(left - 8, y + 4, "%.0f" % v, 11, "end", "#666"))
    out.append(text(left - 8, top - 10, "ms", 11, "end", "#666"))
    out.append(text(left + pw / 2, h - 12, "測定の順番（1 回目から）", 12, "middle", "#666"))
    # 警告線・遅い線は範囲内のときだけ
    for v, color, label in ((warn_ms, C_WARN, "警告線"), (slow_ms, C_SLOW, "遅い線")):
        if v <= vmax:
            out.append('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="%s" stroke-width="1.5" stroke-dasharray="2 4"/>\n'
                       % (left, py(v), left + pw, py(v), color))
            out.append(text(left + pw - 4, py(v) - 4, "%s %g" % (label, v), 11, "end", color))
    # 中央値・p95
    for v, color, label in ((st["median"], C_MEDIAN, "中央値"), (st["p95"], C_P95, "p95")):
        if v is not None:
            out.append('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="%s" stroke-width="1.5" stroke-dasharray="8 4"/>\n'
                       % (left, py(v), left + pw, py(v), color))
            out.append(text(left + 4, py(v) - 4, "%s %s" % (label, _fmt(v)), 11, "start", color))
    # 折れ線（成功した点だけ）と点
    pts = ["%.1f,%.1f" % (px(i), py(m["ms"])) for i, m in enumerate(ms_list) if m["ok"]]
    if len(pts) > 1:
        out.append('<polyline points="%s" fill="none" stroke="#9ecae1" stroke-width="1.5"/>\n' % " ".join(pts))
    for i, m in enumerate(ms_list):
        if m["ok"]:
            out.append('<circle cx="%.1f" cy="%.1f" r="3.5" fill="#3182bd"/>\n' % (px(i), py(m["ms"])))
        else:
            x, y = px(i), top + ph - 8
            out.append('<path d="M%.1f %.1f l8 8 m0 -8 l-8 8" transform="translate(-4 -4)" stroke="%s" stroke-width="2" fill="none"/>\n'
                       % (x, y, C_ERR))
    out.append('<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="#888"/>\n' % (left, top + ph, left + pw, top + ph))
    out.append("</svg>\n")
    return "".join(out)
