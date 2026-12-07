import json
import os
import sys
import unittest
from xml.dom import minidom

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, ".."))

from tracelib import gaps, model, svg_trace  # noqa: E402

REPO = os.path.abspath(os.path.join(HERE, "..", "..", "..", "..", ".."))
SAMPLE = os.path.join(REPO, "api", "app", "Debug", "LatencyTrace", "sample-trace.json")


def make(calls, r0=0.0, r1=100.0, truncated=False, routing=(0.0, 0.0), terminate=None):
    """response 区間 [r0, r1] の最小のトレース。calls は (start, ms, caller, stack, kind) か dict。"""
    cs = []
    for c in calls:
        start, ms = c[0], c[1]
        caller = c[2] if len(c) > 2 else "app/Repositories/XRepository.php:10"
        stack = c[3] if len(c) > 3 else []
        kind = c[4] if len(c) > 4 else "sql"
        cs.append({"kind": kind, "start_ms": start, "ms": ms, "connection": "shard1", "label": "select ?",
                   "caller": caller, "stack": stack, "result": None})
    t = {"schema": 1, "total_ms": r1, "total_with_terminate_ms": r1 + 5, "memory_peak_bytes": 1, "truncated": truncated,
         "sections": [{"kind": "boot", "start_ms": 0.0, "end_ms": r0}, {"kind": "routing", "start_ms": r0, "end_ms": r0},
                      {"kind": "response", "start_ms": r0, "end_ms": r1}, {"kind": "terminate", "start_ms": r1, "end_ms": r1 + 5}],
         "calls": cs, "tx": []}
    return model.sanitize_trace(t)


def identity_terms(g):
    """恒等式: 長さ = 実効 ms + 帰属した隙間 + 微小 + 応答作成。(左辺, 右辺, 項数)"""
    right = g["effective_ms"] + g["gap_ms"] + g["micro_ms"] + (g["tail_ms"] or 0.0)
    return g["length_ms"], right, 4


def a(name, line=1):
    return "app/Repositories/%s.php:%d" % (name, line)


class GapComputeTest(unittest.TestCase):
    def test_design_example_nested_and_identity(self):
        g = gaps.compute(make([(10, 40, a("A")), (20, 10, a("B")), (60, 10, a("C"))]))
        self.assertEqual([x["class"] for x in g["gaps"]], ["A", "C"])
        self.assertEqual([round(x["ms"], 6) for x in g["gaps"]], [10, 10])
        self.assertAlmostEqual(g["effective_ms"], 50.0)  # A 40 + B 0 + C 10
        self.assertAlmostEqual(g["tail_ms"], 30.0)
        left, right, n = identity_terms(g)
        self.assertAlmostEqual(left, 100.0)
        self.assertAlmostEqual(left, right, delta=0.01 * n)

    def test_overlap_counts_once(self):
        g = gaps.compute(make([(10, 30, a("A")), (30, 30, a("B"))]))  # B は 30〜60。cursor 40 から 20 だけ
        self.assertAlmostEqual(g["effective_ms"], 50.0)
        self.assertEqual(len(g["gaps"]), 1)
        self.assertAlmostEqual(g["tail_ms"], 40.0)

    def test_sorted_by_start_stable(self):
        g = gaps.compute(make([(60, 10, a("C")), (10, 10, a("A"))]))
        self.assertEqual([x["class"] for x in g["gaps"]], ["A", "C"])

    def test_clip_to_response(self):
        # boot 内・境目をまたぐ・response 後（terminate 内）の呼び出し
        t = make([(5, 2, a("Boot")), (15, 10, a("Cross")), (50, 5, a("In")), (95, 20, a("Late")), (120, 3, a("Term"))], r0=20.0, r1=100.0)
        g = gaps.compute(t)
        self.assertAlmostEqual(g["length_ms"], 80.0)
        # Cross は [20,25] に切られ先頭の隙間なし。In の手前 25〜50、Late は [95,100] に切られ 55〜95 が隙間
        self.assertEqual([(x["class"], round(x["ms"], 6)) for x in g["gaps"]], [("In", 25.0), ("Late", 40.0)])
        self.assertAlmostEqual(g["tail_ms"], 0.0)
        left, right, n = identity_terms(g)
        self.assertAlmostEqual(left, right, delta=0.01 * n)

    def test_first_gap_from_r0(self):
        g = gaps.compute(make([(30, 5, a("A"))], r0=20.0, r1=60.0))
        self.assertAlmostEqual(g["gaps"][0]["start_ms"], 20.0)
        self.assertAlmostEqual(g["gaps"][0]["ms"], 10.0)

    def test_base_frame_skipped_for_attribution(self):
        base = "packages/nexus-core/src/Repositories/Master/_BaseMstRepository.php:62"
        t = make([(10, 1, base, [a("MstItemRepository", 15), "app/Domain/UseCases/HomeUseCase.php:3"], "master_cache"),
                  (30, 1, "app/Repositories/_BaseTrxRepository.php:9", [a("TrxRepo", 7)])])
        g = gaps.compute(t)
        self.assertEqual([x["class"] for x in g["gaps"]], ["MstItemRepository", "TrxRepo"])
        self.assertEqual(g["gaps"][0]["where"], a("MstItemRepository", 15))
        # 積み上げは業務フレームより上だけ
        by = {c["class"]: c for c in g["by_class"]}
        self.assertAlmostEqual(by["MstItemRepository"]["self_ms"], 10.0)
        self.assertAlmostEqual(by["MstItemRepository"]["incl_ms"], 10.0)
        self.assertAlmostEqual(by["HomeUseCase"]["incl_ms"], 10.0)
        self.assertAlmostEqual(by["HomeUseCase"]["self_ms"], 0.0)
        self.assertNotIn("_BaseMstRepository", by)

    def test_base_frame_without_business_falls_back_to_caller(self):
        base = "packages/nexus-maintenance/src/Services/MaintenanceService.php:52"
        g = gaps.compute(make([(10, 1, base, ["packages/nexus-maintenance/src/Services/MaintenanceService.php:34"])]))
        self.assertEqual(g["gaps"][0]["class"], "MaintenanceService")

    def test_caller_null_is_unknown(self):
        g = gaps.compute(make([(10, 1, None)]))
        self.assertEqual(g["gaps"][0]["class"], gaps.UNKNOWN)
        self.assertEqual(g["rows"][0]["class"], gaps.UNKNOWN)

    def test_stack_inclusion(self):
        t = make([(10, 1, a("Repo"), ["app/Domain/UseCases/HomeUseCase.php:3", "app/Domain/UseCases/OuterUseCase.php:4"]),
                  (30, 1, a("Repo"), ["app/Domain/UseCases/HomeUseCase.php:3"])])
        by = {c["class"]: c for c in gaps.compute(t)["by_class"]}
        self.assertAlmostEqual(by["Repo"]["self_ms"], 29.0)
        self.assertAlmostEqual(by["HomeUseCase"]["incl_ms"], 29.0)
        self.assertAlmostEqual(by["OuterUseCase"]["incl_ms"], 10.0)

    def test_tail_is_separate_frame(self):
        g = gaps.compute(make([(10, 10, a("A"))]))
        self.assertAlmostEqual(g["tail_ms"], 80.0)
        self.assertNotIn("tail", [x["class"] for x in g["gaps"]])
        self.assertEqual(len(g["gaps"]), 1)

    def test_truncated_has_warning_and_no_tail(self):
        g = gaps.compute(make([(10, 10, a("A"))], truncated=True))
        self.assertIsNone(g["tail_ms"])
        self.assertIn("打ち切られた", g["warning"])
        self.assertEqual(len(g["gaps"]), 1)
        self.assertIsNone(gaps.compute(make([(10, 10, a("A"))]))["warning"])

    def test_tiny_gaps_are_not_rows(self):
        g = gaps.compute(make([(10, 10, a("A")), (20.03, 10, a("B")), (50, 1, a("C"))]))
        self.assertEqual([x["class"] for x in g["gaps"]], ["A", "C"])
        self.assertEqual(g["micro_count"], 1)
        self.assertAlmostEqual(g["micro_ms"], 0.03)
        left, right, n = identity_terms(g)
        self.assertAlmostEqual(left, right, delta=0.01 * n)

    def test_mget_zero_ms_is_ignored_in_gaps(self):
        t = make([(10, 5, a("A")), (40, 0.0, a("Mget"), [], "redis"), (60, 5, a("C"))])
        g = gaps.compute(t)
        self.assertEqual([x["class"] for x in g["gaps"]], ["A", "C"])
        self.assertEqual(len(t["calls"]), 3)  # 元の呼び出しの行は残る
        self.assertEqual(len(model.group_calls(t["calls"])), 3)
        left, right, n = identity_terms(g)
        self.assertAlmostEqual(left, right, delta=0.01 * n)

    def test_no_response_section(self):
        t = make([(10, 1)])
        t["sections"] = [s for s in t["sections"] if s["kind"] != "response"]
        self.assertFalse(gaps.compute(t)["available"])

    def test_rows_group_by_caller(self):
        g = gaps.compute(make([(10, 1, a("A", 5)), (20, 1, a("A", 5)), (30, 1, a("A", 6))]))
        self.assertEqual(sorted((r["caller"], r["count"]) for r in g["rows"]), [(a("A", 5), 2), (a("A", 6), 1)])

    def test_sample_identity(self):
        with open(SAMPLE, encoding="utf-8") as f:
            t = model.sanitize_trace(json.load(f))
        g = gaps.compute(t)
        self.assertAlmostEqual(g["length_ms"], 107.0)
        # boot 内の redis（12 ms）は数えない。先頭の隙間は 24.0〜30.2 → sys_deploy 行
        self.assertEqual(g["gaps"][0]["class"], "SysDeployRepository")
        self.assertEqual(g["gaps"][1]["class"], "MstItemRepository")  # master_cache は stack[0] へ
        left, right, n = identity_terms(g)
        self.assertAlmostEqual(left, right, delta=0.01 * n)


class GapSvgTest(unittest.TestCase):
    def doc(self, trace):
        return model.build_trace_json({"name": "x/y", "method": "POST", "path": "/api/x/y"}, [trace, trace, trace])

    def svg(self, trace):
        s = svg_trace.trace_svg(self.doc(trace))
        minidom.parseString(s.encode("utf-8"))
        return s

    def test_gap_band_and_rows_in_svg(self):
        s = self.svg(make([(10, 40, a("A")), (20, 10, a("B")), (60, 10, a("C"))]))
        for w in ("処理（呼び出しの間）", "処理（PHP＋未計測）", "応答作成", "推定", "呼び出し元別の合計", svg_trace.C_GAP, svg_trace.C_TAIL):
            self.assertIn(w, s)

    def test_sample_svg(self):
        with open(SAMPLE, encoding="utf-8") as f:
            s = self.svg(model.sanitize_trace(json.load(f)))
        self.assertIn("処理（呼び出しの間）", s)
        self.assertIn("MstItemRepository", s)

    def test_truncated_warning_in_svg(self):
        s = self.svg(make([(10, 10, a("A"))], truncated=True))
        self.assertIn("打ち切られたため", s)
        self.assertIn("求められません", s)

    def test_unknown_caller_label(self):
        self.assertIn("呼び出し元不明", self.svg(make([(10, 10, None)])))

    def test_color_constants_do_not_clash(self):
        from tracelib import paths
        paths.use_latency_lib()
        from lib import svg as svglib
        used = {svg_trace.C_SQL, svg_trace.C_REDIS, svg_trace.C_MASTER, svglib.C_MEAN, svglib.C_MEDIAN,
                svglib.C_P95, svglib.C_WARN, svglib.C_SLOW, svglib.C_ERR}
        self.assertNotIn(svg_trace.C_GAP, used)
        self.assertNotIn(svg_trace.C_TAIL, used)

    def test_no_absolute_path_or_secret(self):
        s = self.svg(make([(10, 10, a("A"))]))
        self.assertNotIn("/Users/", s)
        self.assertNotIn("/home/", s)


if __name__ == "__main__":
    unittest.main()
