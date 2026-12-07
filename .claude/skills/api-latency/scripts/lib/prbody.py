"""PR 本文の「応答時間」節の生成と置換。"""
import re
from urllib.parse import quote

START = "<!-- latency:start -->"
END = "<!-- latency:end -->"
_RE = re.compile(re.escape(START) + r".*?" + re.escape(END), re.DOTALL)  # 既定のマーカー用（互換のため残す）


class MarkerError(Exception):
    pass


def replace_section(body, section, start=START, end=END):
    """マーカーの間を置換する。無ければ末尾に追加する。同じ section なら何度やっても同じ結果。
    start / end で別のマーカーを使える（api-trace が同じ PR に別の節を貼る）。"""
    body = body or ""
    ns, ne = body.count(start), body.count(end)
    if (ns, ne) not in ((0, 0), (1, 1)) or (ns == 1 and body.index(start) > body.index(end)):
        raise MarkerError("PR 本文のマーカーが壊れています（%s が %d 個、%s が %d 個）。"
                          "それぞれ 1 個ずつ（START が先）にするか、両方消してから実行してください" % (start, ns, end, ne))
    block = start + "\n" + section.strip("\n") + "\n" + end
    rx = _RE if (start, end) == (START, END) else re.compile(re.escape(start) + r".*?" + re.escape(end), re.DOTALL)
    body = body or ""
    if rx.search(body):
        return rx.sub(lambda m: block, body, count=1)
    sep = "\n\n" if body.strip() else ""
    return body.rstrip("\n") + sep + block + "\n"


def image_url(owner_repo, branch, path):
    return "https://github.com/%s/blob/%s/%s?raw=true" % (owner_repo, quote(branch, safe="/"), quote(path, safe="/"))


def _ms(v):
    return "-" if v is None else "%.1f" % v


def build_section(result, owner_repo, branch, dir_path, files):
    """files: 結果ディレクトリ内の画像ファイル名（summary.* と api-*.*）。"""
    c = result["conditions"]
    t = result["thresholds"]
    lines = ["## 応答時間", ""]
    lines.append("- 測定日時: %s / シナリオ: %s / 1 API あたり %d 回（ウォームアップ %d 回は除く）"
                 % (c["measured_at"], c["scenario"], c["count"], c["warmup"]))
    lines.append("- 環境: %s（%s コア）/ %s / ブランチ `%s`（%s）"
                 % (c["cpu_model"], c["cpu_logical_cores"], c["os"], c["git_branch"], c["git_commit"]))
    lines.append("- 判定: p95 が %g ms 超で「注意」、%g ms 超で「遅い」（既定値は仮置き）。時間の単位は ms" % (t["warn_ms"], t["slow_ms"]))
    lines.append("")
    lines.append("| API | 平均 | 中央値 | p95 | 最大 | エラー | 判定 |")
    lines.append("|---|---:|---:|---:|---:|---:|---|")
    for a in result["apis"]:
        s = a["stats"]
        verdict = a["verdict"] + (" " + a["flag_text"] if a.get("flag_text") else "")
        lines.append("| %s | %s | %s | %s | %s | %d | %s |" % (
            a["name"], _ms(s["mean"]), _ms(s["median"]), _ms(s["p95"]), _ms(s["max"]), s["errors"], verdict))
    lines.append("")
    summary = [f for f in files if f.startswith("summary.")]
    for f in summary:
        lines.append("![summary](%s)" % image_url(owner_repo, branch, dir_path + "/" + f))
        lines.append("")
    by_stem = {}
    for f in files:
        by_stem[f.rsplit(".", 1)[0]] = f
    from .images import api_file_stem
    for a in result["apis"]:
        f = by_stem.get(api_file_stem(a["index"], a["name"]))
        if f:
            lines.append("**%s**" % a["name"])
            lines.append("")
            lines.append("![%s](%s)" % (a["name"], image_url(owner_repo, branch, dir_path + "/" + f)))
            lines.append("")
    lines.append("画像はブランチ `%s` にあります。この PR のマージ後に削除してかまいません。" % branch)
    return "\n".join(lines)
