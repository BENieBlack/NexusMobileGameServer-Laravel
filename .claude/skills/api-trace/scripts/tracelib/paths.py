"""api-latency の scripts/ を import できるようにする（設計 8 節 案 A）。

api-latency の `lib/` と同名にならないよう、api-trace の自作は `tracelib/` に置く。
"""
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
SCRIPTS_DIR = os.path.dirname(HERE)
SKILL_DIR = os.path.dirname(SCRIPTS_DIR)
LATENCY_SCRIPTS = os.path.join(os.path.dirname(SKILL_DIR), "api-latency", "scripts")
LATENCY_SCENARIOS = os.path.join(os.path.dirname(SKILL_DIR), "api-latency", "scenarios")


def use_latency_lib():
    """api-latency の scripts/ を sys.path の先頭に足す（1 回だけ）。
    注意: 同じプロセスで標準ライブラリの `trace` を import しないこと（本スキルの入口 trace.py と同名）。"""
    if not os.path.isdir(os.path.join(LATENCY_SCRIPTS, "lib")):
        raise ImportError("api-latency スキルが見つかりません（%s）。api-trace はこれに依存します" % LATENCY_SCRIPTS)
    if LATENCY_SCRIPTS not in sys.path:
        sys.path.insert(0, LATENCY_SCRIPTS)


def repo_root():
    return os.path.abspath(os.path.join(SKILL_DIR, "..", "..", ".."))
