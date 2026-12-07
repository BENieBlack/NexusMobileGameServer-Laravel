"""trace.json → SVG → PNG（Chrome があれば。無ければ SVG のまま）。"""
import json
import os
import sys

from . import model, paths, svg_trace

paths.use_latency_lib()
from lib import images  # noqa: E402
from lib import svg as svglib  # noqa: E402


def file_stem(index, name):
    return "trace-%02d-%s" % (index, svglib.slug(name))


def render_one(doc, out_dir, stem, latency=None, chrome="auto"):
    """画像を 1 枚作ってファイル名を返す。chrome="auto" は自動検出、None は SVG のまま。"""
    if chrome == "auto":
        chrome = images.find_chrome()
    text = svg_trace.trace_svg(doc, latency)
    sp = os.path.join(out_dir, stem + ".svg")
    with open(sp, "w", encoding="utf-8") as f:
        f.write(text)
    if chrome:
        pp = os.path.join(out_dir, stem + ".png")
        if images.to_png(chrome, sp, pp):
            os.remove(sp)
            return stem + ".png"
        print("警告: %s の PNG 化に失敗。SVG を残します。" % stem, file=sys.stderr)
    return stem + ".svg"


def write_json(path, data):
    with open(path, "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False, indent=2)
        f.write("\n")


def read_trace_json(path):
    with open(path, encoding="utf-8") as f:
        return model.load_trace_json(json.load(f))
