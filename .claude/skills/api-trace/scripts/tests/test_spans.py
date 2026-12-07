import hashlib
import json
import os
import sys
import unittest
from xml.dom import minidom

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, ".."))

from tracelib import gaps, model, spans, svg_trace  # noqa: E402

REPO = os.path.abspath(os.path.join(HERE, "..", "..", "..", "..", ".."))
SAMPLE = os.path.join(REPO, "api", "app", "Debug", "LatencyTrace", "sample-trace.json")
SAMPLE_SPANS = os.path.join(REPO, "api", "app", "Debug", "LatencyTrace", "sample-trace-spans.json")
SPEC = {"name": "player/me", "method": "POST", "path": "/api/player/me"}


def make(span_defs, call_defs=(), r0=0.0, r1=100.0, schema=2):
    """schema 2 の最小のトレース。span_defs は (id, parent, start, ms, label)、call_defs は (start, ms, span の id)。"""
    sp = [{"id": i, "parent": p, "kind": "custom", "label": label, "start_ms": s, "ms": ms}
          for i, p, s, ms, label in span_defs]
    cs = [{"kind": "sql", "start_ms": s, "ms": ms, "connection": "shard1", "label": "select ?",
           "caller": "app/Repositories/XRepository.php:10", "stack": [], "result": None, "span": sid}
          for s, ms, sid in call_defs]
    raw = {"schema": schema, "total_ms": r1, "total_with_terminate_ms": r1 + 5, "memory_peak_bytes": 1, "truncated": False,
           "spans": sp, "spans_truncated": False,
           "sections": [{"kind": "boot", "start_ms": 0.0, "end_ms": r0}, {"kind": "routing", "start_ms": r0, "end_ms": r0},
                        {"kind": "response", "start_ms": r0, "end_ms": r1}, {"kind": "terminate", "start_ms": r1, "end_ms": r1 + 5}],
           "calls": cs, "tx": []}
    return model.sanitize_trace(raw)


def by_label(sv):
    return {s["label"]: s for s in sv["spans"]}


def check_identity(test, sv):
    """恒等式（4.5.4）: Σ php_self ＋ 区間の外の時間 ＝ PHP 全体（2 桁丸めの誤差の範囲）。"""
    n = len(sv["spans"]) + 2
    test.assertAlmostEqual(sv["sum_php_self"] + sv["outside_ms"], sv["php_total"], delta=0.01 * n)


class SpanComputeTest(unittest.TestCase):
    def test_self_and_php_self(self):
        # A [10,90]、その子 B [20,50]。B の中に SQL [25,35]、A の直下に SQL [60,70]
        t = make([(1, None, 10, 80, "A"), (2, 1, 20, 30, "B")], [(25, 10, 2), (60, 10, 1)])
        sv = spans.compute(t)
        s = by_label(sv)
        self.assertAlmostEqual(s["A"]["self_ms"], 50.0)  # 80 − 30
        self.assertAlmostEqual(s["A"]["php_self"], 40.0)  # 50 − 10
        self.assertAlmostEqual(s["B"]["self_ms"], 30.0)
        self.assertAlmostEqual(s["B"]["php_self"], 20.0)
        self.assertAlmostEqual(sv["php_total"], 80.0)  # 100 − 20
        self.assertAlmostEqual(sv["outside_ms"], 20.0)  # 0〜10 と 90〜100
        check_identity(self, sv)

    def test_overlapping_calls_use_effective_ms_and_clamp(self):
        # 重なる 2 つの SQL（[20,60] と [30,50]）は実効 40 ms。元の ms の合計 60 を引くと負になるので 0 にクランプ
        t = make([(1, None, 10, 50, "A")], [(20, 40, 1), (30, 20, 1)])
        sv = spans.compute(t)
        a = by_label(sv)["A"]
        self.assertAlmostEqual(a["php_self"], 10.0)  # 50 − 実効 40
        t2 = make([(1, None, 10, 30, "A")], [(10, 40, 1)])  # 区間より長い呼び出し（丸め誤差の想定）→ 負は 0
        self.assertEqual(by_label(spans.compute(t2))["A"]["php_self"], 0.0)
        check_identity(self, sv)

    def test_identity_with_calls_outside_spans(self):
        t = make([(1, None, 30, 40, "A")], [(5, 3, None), (35, 5, 1), (80, 4, None)])
        sv = spans.compute(t)
        self.assertAlmostEqual(sv["php_total"], 100 - 12)
        self.assertAlmostEqual(sv["outside_ms"], 100 - 40 - 7)
        check_identity(self, sv)

    def test_sample_spans_identity(self):
        with open(SAMPLE_SPANS, encoding="utf-8") as f:
            sv = spans.compute(model.sanitize_trace(json.load(f)))
        self.assertTrue(sv["available"])
        check_identity(self, sv)
        # boot・routing・terminate は PHP 全体（分母）に入れない
        self.assertAlmostEqual(sv["php_total"], sv["response_ms"] - sv["inside_calls_ms"])

    def test_ratio_and_notable(self):
        # PHP 全体 = 100。A: php_self 10（10%・要注意）、B: 0.5（0.5%）、C: 4（4%・5% 未満）、
        t = make([(1, None, 0, 10, "A"), (2, None, 10, 0.5, "B"), (3, None, 20, 4, "C")], r1=100.0)
        sv = spans.compute(t)
        s = by_label(sv)
        self.assertAlmostEqual(s["A"]["ratio"], 0.10)
        self.assertTrue(s["A"]["notable"])
        self.assertFalse(s["B"]["notable"])
        self.assertFalse(s["C"]["notable"])  # 4% は 5% 未満
        self.assertTrue(spans.is_notable(1.0, 20.0))  # ちょうど 1 ms・5%
        self.assertFalse(spans.is_notable(0.9, 10.0))  # 9% でも 1 ms 未満は付けない
        self.assertFalse(spans.is_notable(5.0, 0.0))

    def test_slow_rows_sorted_by_php_self_desc_top_10(self):
        defs = [(i + 1, None, i * 8, 1 + i, "L%d" % i) for i in range(12)]
        sv = spans.compute(make(defs))
        rows = spans.slow_rows(sv)
        self.assertEqual(len(rows), 10)
        self.assertEqual([r["label"] for r in rows][:3], ["L11", "L10", "L9"])
        self.assertEqual([r["php_self"] for r in rows], sorted([r["php_self"] for r in rows], reverse=True))

    def test_schema1_and_empty_spans_not_available(self):
        with open(SAMPLE, encoding="utf-8") as f:
            self.assertFalse(spans.compute(model.sanitize_trace(json.load(f)))["available"])
        self.assertFalse(spans.compute(make([]))["available"])


class TimelineRowsTest(unittest.TestCase):
    def test_nested_rows_in_start_order_with_depth(self):
        t = make([(1, None, 10, 80, "A"), (2, 1, 20, 30, "B"), (3, 2, 25, 10, "C"), (4, 1, 60, 20, "D")])
        rows, rest = spans.timeline_rows(spans.compute(t), t)
        self.assertEqual([(r["label"], r["depth"]) for r in rows], [("A", 1), ("B", 2), ("C", 3), ("D", 2)])
        self.assertEqual(rest["rows"], 0)

    def test_depth_over_6_folded_into_parent(self):
        defs = [(i, i - 1 if i > 1 else None, i, 90 - i, "S%d" % i) for i in range(1, 9)]  # 深さ 1〜8 の鎖
        t = make(defs)
        sv = spans.compute(t)
        rows, _ = spans.timeline_rows(sv, t)
        self.assertEqual([r["depth"] for r in rows], [1, 2, 3, 4, 5, 6])
        self.assertEqual(rows[-1]["folded"], 2)
        # まとめた子孫の php_self も深さ 6 の行に入る（全行の合計は変わらない）
        self.assertAlmostEqual(sum(r["php_self"] for r in rows), sv["sum_php_self"])

    def test_top_30_with_children_keeps_parent_in_real_trace(self):  # 実際のトレースの形（親が長いので順位だけで残る）。祖先を足す処理そのものは test_select_rows_*
        # 親 P の下に 40 個の子（行は 41 本）。上位 30 件に絞っても、残る子の親 P は残る
        defs = [(1, None, 0, 100, "P")] + [(i + 2, 1, 1 + i * 2, 1.0 + i * 0.01, "K%d" % i) for i in range(40)]
        t = make(defs)
        rows, rest = spans.timeline_rows(spans.compute(t), t)
        labels = [r["label"] for r in rows]
        self.assertIn("P", labels)
        self.assertLessEqual(len(rows), spans.TOP_ROWS + 1)
        self.assertGreater(rest["rows"], 0)
        # 残った行の親は必ず残っている
        self.assertEqual(sum(1 for r in rows if r["depth"] == 2), len(rows) - 1)

    def test_small_parent_kept_when_deep_child_ranks(self):
        # 深い子が長く、親 B（ms は子より短くなりえないので、兄弟 40 個で上位を埋める）でも祖先の鎖が残る
        defs = [(1, None, 0, 100, "A"), (2, 1, 1, 50, "B"), (3, 2, 2, 40, "C")]
        defs += [(i + 4, None, 0, 1.0 + i * 0.01, "N%d" % i) for i in range(40)]
        t = make(defs)
        rows, _ = spans.timeline_rows(spans.compute(t), t)
        labels = [r["label"] for r in rows]
        for need in ("A", "B", "C"):
            self.assertIn(need, labels)

    def test_consecutive_same_label_siblings_bundle_to_times_n(self):
        defs = [(1, None, 0, 90, "P")] + [(i + 2, 1, 1 + i * 5, 2.0, "Svc::run") for i in range(5)] + [(7, 1, 40, 3.0, "Other")]
        t = make(defs)
        sv = spans.compute(t)
        rows, _ = spans.timeline_rows(sv, t)
        run = [r for r in rows if r["label"] == "Svc::run"]
        self.assertEqual(len(run), 1)
        self.assertEqual(run[0]["count"], 5)
        self.assertAlmostEqual(run[0]["ms"], 10.0)
        self.assertEqual([r["label"] for r in rows], ["P", "Svc::run", "Other"])

    def test_not_consecutive_or_different_parent_not_bundled(self):
        defs = [(1, None, 0, 90, "P"), (2, 1, 1, 2.0, "X"), (3, 1, 5, 2.0, "Y"), (4, 1, 9, 2.0, "X")]
        t = make(defs)
        rows, _ = spans.timeline_rows(spans.compute(t), t)
        self.assertEqual([r["label"] for r in rows], ["P", "X", "Y", "X"])

    def test_unspanned_calls_become_rows_spanned_do_not(self):
        t = make([(1, None, 30, 40, "A")], [(5, 3, None), (35, 5, 1)])
        rows, _ = spans.timeline_rows(spans.compute(t), t)
        self.assertEqual([r["kind"] for r in rows], ["call", "span"])
        self.assertEqual(rows[1]["calls"], [1])


class SpanEdgeCaseTest(unittest.TestCase):
    def test_span_starting_before_response_is_clipped(self):
        # 区間 [0, 50] が response [20, 100] の前から始まる。切らないと php_self 50 ＋ 外 50 で 100 になり PHP 全体 80 と合わない
        sv = spans.compute(make([(1, None, 0, 50, "A")], r0=20.0))
        self.assertAlmostEqual(by_label(sv)["A"]["php_self"], 30.0)
        self.assertAlmostEqual(sv["outside_ms"], 50.0)
        self.assertAlmostEqual(sv["php_total"], 80.0)
        check_identity(self, sv)
        self.assertAlmostEqual(by_label(sv)["A"]["ms"], 50.0)  # 表示する ms は元の値

    def test_span_ending_after_response_is_clipped(self):
        sv = spans.compute(make([(1, None, 60, 80, "A"), (2, 1, 70, 20, "B")], r1=100.0))
        check_identity(self, sv)
        self.assertAlmostEqual(by_label(sv)["A"]["self_ms"], 20.0)  # 切った 40 − 子 20

    def test_call_straddling_span_boundary(self):
        # SQL [45, 65] が区間 A [10, 50] をはみ出す（span は A）。A の php_self は 40 − 実効 20 = 20、はみ出しは丸め誤差として扱う
        sv = spans.compute(make([(1, None, 10, 40, "A")], [(45, 20, 1)]))
        self.assertAlmostEqual(by_label(sv)["A"]["php_self"], 20.0)
        self.assertAlmostEqual(sv["php_total"], 80.0)
        # はみ出しが大きいと恒等式は崩れる（ここは 15 ms の極端な例）が、実機のはみ出しは ±0.01 ms 程度で丸め誤差とみなす
        sv2 = spans.compute(make([(1, None, 10, 40, "A")], [(45, 5.005, 1)]))
        check_identity(self, sv2)

    def test_all_tiny_and_parent_without_children(self):
        # 全部 0.05 ms 未満の区間、親だけで子の無い区間。落ちずに計算でき、恒等式が成り立つ
        defs = [(i + 1, None, i * 1.0, 0.04, "T%d" % i) for i in range(5)]
        sv = spans.compute(make(defs))
        self.assertTrue(sv["available"])
        check_identity(self, sv)
        sv = spans.compute(make([(1, None, 10, 50, "OnlyParent")]))
        s = by_label(sv)["OnlyParent"]
        self.assertAlmostEqual(s["self_ms"], 50.0)
        self.assertAlmostEqual(s["php_self"], 50.0)
        rows, rest = spans.timeline_rows(sv, make([(1, None, 10, 50, "OnlyParent")]))
        self.assertEqual(len(rows), 1)

    def test_deep_chain_1499_does_not_recurse(self):
        defs = [(i, i - 1 if i > 1 else None, 0.0, 90.0, "D%d" % i) for i in range(1, 1500)]
        t = make(defs)
        sv = spans.compute(t)
        rows, _ = spans.timeline_rows(sv, t)
        self.assertEqual(len(rows), spans.MAX_DEPTH)
        self.assertEqual(rows[-1]["folded"], 1499 - spans.MAX_DEPTH)
        self.assertLessEqual(len(spans.slow_rows(sv)), spans.SLOW_TOP_N)

    def test_select_rows_adds_ancestors_of_small_parent(self):
        # 親の行（ms が小さい）は上位に入らないが、残る子の親なので足される
        rows = [{"ms": 0.1, "parent_row": None}, {"ms": 0.2, "parent_row": 0}, {"ms": 5.0, "parent_row": 1}]
        rows += [{"ms": 1.0 + i * 0.01, "parent_row": None} for i in range(10)]
        keep = spans.select_rows(rows, top=3)
        self.assertTrue({0, 1, 2} <= keep)  # 孫（5.0）を残すと親 1・祖父 0 も残る
        self.assertEqual(len(keep), 3 + 2)  # 上位 3（5.0 と別の 2 行）＋ 祖先 2
        self.assertEqual(spans.select_rows(rows[:2], top=3), {0, 1})  # 上限以下は全部

    def test_slow_rows_bundle_sum_ranking_ratio_notable(self):
        # 同じラベルの葉 4 つ（各 0.4 ms）は束ねて 1.6 ms。単独の 1.0 ms の区間より上位で、PHP 全体 20 ms の 8% で要注意
        defs = [(1, None, 0, 0.4, "Bundle"), (2, None, 1, 0.4, "Bundle"), (3, None, 2, 0.4, "Bundle"), (4, None, 3, 0.4, "Bundle"),
                (5, None, 10, 1.0, "Single")]
        t = make(defs, r1=20.0)
        rows = spans.slow_rows(spans.compute(t))
        self.assertEqual([r["label"] for r in rows], ["Bundle", "Single"])
        self.assertEqual(rows[0]["count"], 4)
        self.assertAlmostEqual(rows[0]["php_self"], 1.6)
        self.assertAlmostEqual(rows[0]["ratio"], 1.6 / 20.0)  # PHP 全体 = 20（呼び出し 0）
        self.assertTrue(rows[0]["notable"])  # 個々は 1 ms 未満だが、束ねた合計で判定
        self.assertTrue(rows[1]["notable"])  # 1.0 ms・5%

    def test_folded_descendant_calls_go_to_depth_6_row(self):
        defs = [(i, i - 1 if i > 1 else None, i, 90 - i, "S%d" % i) for i in range(1, 9)]
        t = make(defs, [(8.5, 1.0, 8)])  # 深さ 8 の区間に属する呼び出し
        sv = spans.compute(t)
        rows, _ = spans.timeline_rows(sv, t)
        self.assertEqual(rows[-1]["depth"], 6)
        self.assertEqual(rows[-1]["calls"], [0])

    def test_span_bands_dark_is_self_time_only(self):
        # A [10, 90]: 子 B [20, 40]・A 直下の SQL [60, 70]。濃い帯は B と SQL を除いた [10,20] [40,60] [70,90]
        t = make([(1, None, 10, 80, "A"), (2, 1, 20, 20, "B")], [(60, 10, 1)])
        sv = spans.compute(t)
        row = [r for r in spans.timeline_rows(sv, t)[0] if r["label"] == "A"][0]
        bands = svg_trace._span_bands(row, sv, t, lambda v: float(v))
        self.assertEqual(bands[0], (10.0, 80.0, svg_trace.C_SPAN))
        dark = [(x, x + w) for x, w, c in bands if c == svg_trace.C_SPAN_SELF]
        self.assertEqual(dark, [(10.0, 20.0), (40.0, 60.0), (70.0, 90.0)])


class SpanSvgTest(unittest.TestCase):
    def doc(self, t):
        return model.build_trace_json(SPEC, [t, t, t])

    def sample_doc(self):
        with open(SAMPLE_SPANS, encoding="utf-8") as f:
            return model.build_trace_json(SPEC, [json.load(f)] * 3)

    def test_sample_spans_svg_is_valid_xml_with_slow_table(self):
        s = svg_trace.trace_svg(self.sample_doc())
        minidom.parseString(s.encode("utf-8"))
        for w in ("遅い区間", "php_self", "要注意", "PlayerController::execute", "区間の外のみ", "判定ではありません"):
            self.assertIn(w, s)

    def test_slow_table_order_and_gap_row_only_outside(self):
        s = svg_trace.trace_svg(self.sample_doc())
        i_exec = s.index("Http\\Controllers\\Player\\PlayerController::execute", s.index("遅い区間（"))
        i_tx = s.index("executeWithTransaction", s.index("遅い区間（"))
        self.assertLess(i_tx, i_exec)  # php_self が大きい順（transaction 57.6 > controller 9.6）
        self.assertNotIn("処理（呼び出しの間）（推定）", s)  # 従来の行名ではなく「区間の外のみ」

    def test_schema1_image_unchanged(self):
        with open(SAMPLE, encoding="utf-8") as f:
            raw = json.load(f)
        s1 = svg_trace.trace_svg(model.build_trace_json(SPEC, [raw] * 3))
        self.assertNotIn("遅い区間", s1)
        self.assertNotIn(svg_trace.C_SPAN, s1)
        self.assertIn("処理（呼び出しの間）（推定）", s1)

    def test_empty_spans_same_as_schema1(self):
        t = make([], [(5, 3, None)])
        s = svg_trace.trace_svg(self.doc(t))
        self.assertNotIn("遅い区間", s)
        self.assertIn("処理（呼び出しの間）（推定）", s)

    def test_many_rows_height_capped(self):
        defs = [(1, None, 0, 100, "P")] + [(i + 2, 1, i * 0.4, 0.3, "K%d" % i) for i in range(200)]
        s = svg_trace.trace_svg(self.doc(make(defs)))
        minidom.parseString(s.encode("utf-8"))
        h = int(s.split('height="')[1].split('"')[0])
        self.assertLessEqual(h, svg_trace.MAX_H)
        self.assertIn("残り", s)

    def test_escapes_in_span_label(self):
        t = make([(1, None, 10, 50, "A<B>&C")])
        s = svg_trace.trace_svg(self.doc(t))
        minidom.parseString(s.encode("utf-8"))

    def test_long_labels_fit_columns(self):
        long = "Domain\\" + "VeryLong" * 24 + "::handle"  # 190 文字ほどの有効なラベル
        t = make([(1, None, 10, 50, long), (2, 1, 20, 30, long + "X")])
        svg = svg_trace.trace_svg(self.doc(t))
        doc = minidom.parseString(svg.encode("utf-8"))
        for el in doc.getElementsByTagName("text"):
            txt = "".join(n.data for n in el.childNodes)
            x = float(el.getAttribute("x"))
            if "VeryLong" not in txt:
                continue
            right = x + svg_trace._units(txt) * 5.5
            if x < 100:  # ガントのラベル（左 20〜）は、ガントの開始（x=380）に届かない
                self.assertLess(right, 380, txt)
            else:  # 「遅い区間」の表のラベルは、php_self の列（右端 620）の手前
                self.assertLess(right, 560, txt)

    def test_worst_case_height_fits_notes(self):
        # 区間の行 30＋祖先・呼び出し 30 行の最悪に近い形でも、注記が 3000 px で切れない
        defs, n = [], 1
        for d in range(6):
            defs.append((n, n - 1 if d else None, d * 1.0, 90 - d, "Chain%d::run" % d))
            n += 1
        for i in range(40):
            defs.append((n, 6, 10 + i * 1.5, 1.0, "Leaf%d::go" % i))
            n += 1
        t = make(defs)
        for i in range(60):
            t["calls"].append({"kind": "sql", "start_ms": 2 + i * 0.1, "ms": 0.5, "connection": "shard1", "label": "select %d from t%d" % (i, i),
                               "caller": "app/Repositories/R%d.php:%d" % (i, i), "stack": [], "result": None, "span": None})
        t["calls"].sort(key=lambda c: c["start_ms"])
        old = svg_trace.MAX_H
        svg_trace.MAX_H = 10 ** 6
        try:
            svg = svg_trace.trace_svg(self.doc(t))
        finally:
            svg_trace.MAX_H = old
        self.assertLessEqual(int(svg.split('height="')[1].split('"')[0]), old)

    def test_schema1_svg_identical_to_before_pr5(self):
        # PR 5 の変更前の gaps.py・svg_trace.py で作った SVG の SHA-256。schema 1 の画像を変えない（後方互換）。
        # 画像の仕様を意図して変えるときだけこの値を更新する
        with open(SAMPLE, encoding="utf-8") as f:
            raw = json.load(f)
        t = model.sanitize_trace(raw)
        doc = model.build_trace_json(SPEC, [dict(t, total_ms=150.0), dict(t, total_ms=100.0), dict(t, total_ms=120.0)])
        digest = hashlib.sha256(svg_trace.trace_svg(doc).encode("utf-8")).hexdigest()
        self.assertEqual(digest, "862830853ade1f6d2035249891da3fafa82f27efc0e39a582e0a5c718bcb3610")
