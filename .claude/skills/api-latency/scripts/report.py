#!/usr/bin/env python3
"""result.json から画像を作り直す。使い方: report.py <結果のディレクトリ>"""
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from lib import images  # noqa: E402


def main(argv=None):
    argv = sys.argv[1:] if argv is None else argv
    if len(argv) != 1:
        print("使い方: report.py <結果のディレクトリ>", file=sys.stderr)
        return 2
    d = argv[0]
    try:
        with open(os.path.join(d, "result.json"), encoding="utf-8") as f:
            result = json.load(f)
    except (OSError, ValueError) as e:
        print("エラー: result.json を読めません: %s" % e, file=sys.stderr)
        return 1
    for f in os.listdir(d):
        if f.endswith((".png", ".svg")):
            os.remove(os.path.join(d, f))
    made = images.render_all(result, d)
    print("作成: " + ", ".join(made))
    return 0


if __name__ == "__main__":
    sys.exit(main())
