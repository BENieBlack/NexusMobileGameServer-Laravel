#!/usr/bin/env python3
"""ローカル API 1 回の処理の流れを画像にする。使い方は SKILL.md を参照。

標準ライブラリの `trace` と紛れないよう、本体は tracelib/cli.py に置き、ここは入口だけ。
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from tracelib import cli  # noqa: E402

if __name__ == "__main__":
    sys.exit(cli.main())
