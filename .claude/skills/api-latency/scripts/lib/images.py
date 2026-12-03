"""SVG を書き出し、ヘッドレス Chrome で PNG にする。"""
import os
import re
import shutil
import subprocess
import sys

from . import svg as svglib

MAC_CHROME = "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"


def find_chrome():
    """CHROME_BIN → macOS の Google Chrome → PATH の google-chrome / chromium。無ければ None。"""
    env = os.environ.get("CHROME_BIN")
    if env and os.path.exists(env):
        return env
    if os.path.exists(MAC_CHROME):
        return MAC_CHROME
    for n in ("google-chrome", "chromium", "chromium-browser"):
        p = shutil.which(n)
        if p:
            return p
    return None


def svg_size(text):
    m = re.search(r'width="(\d+)" height="(\d+)"', text)
    return (int(m.group(1)), int(m.group(2))) if m else (980, 600)


def to_png(chrome, svg_path, png_path):
    with open(svg_path, encoding="utf-8") as f:
        w, h = svg_size(f.read())
    cmd = [chrome, "--headless", "--disable-gpu", "--no-sandbox", "--hide-scrollbars",
           "--force-device-scale-factor=1", "--window-size=%d,%d" % (w, h),
           "--screenshot=" + os.path.abspath(png_path), "file://" + os.path.abspath(svg_path)]
    try:
        subprocess.run(cmd, capture_output=True, timeout=60)
    except (OSError, subprocess.SubprocessError):
        return False
    return os.path.exists(png_path) and os.path.getsize(png_path) > 0


def api_file_stem(index, name):
    return "api-%02d-%s" % (index, svglib.slug(name))


def render_all(result, out_dir):
    """result.json の内容から SVG を作り、Chrome があれば PNG にする。作ったファイル名を返す。"""
    warn, slow = result["thresholds"]["warn_ms"], result["thresholds"]["slow_ms"]
    items = [("summary", svglib.summary_svg(
        [{"name": a["name"], "stats": a["stats"], "flags": a.get("flag_text", "")} for a in result["apis"]], warn, slow))]
    for a in result["apis"]:
        items.append((api_file_stem(a["index"], a["name"]), svglib.api_svg(a, warn, slow)))
    chrome = find_chrome()
    if not chrome:
        print("警告: Chrome が見つからないので SVG のまま残します（PR には SVG でも貼れます）。"
              "CHROME_BIN で指定できます。", file=sys.stderr)
    made = []
    for stem, text in items:
        sp = os.path.join(out_dir, stem + ".svg")
        with open(sp, "w", encoding="utf-8") as f:
            f.write(text)
        if chrome:
            pp = os.path.join(out_dir, stem + ".png")
            if svg_to_png_ok(chrome, sp, pp):
                os.remove(sp)
                made.append(stem + ".png")
                continue
            print("警告: %s の PNG 化に失敗。SVG を残します。" % stem, file=sys.stderr)
        made.append(stem + ".svg")
    return made


def svg_to_png_ok(chrome, sp, pp):
    return to_png(chrome, sp, pp)
