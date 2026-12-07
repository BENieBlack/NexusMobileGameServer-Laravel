"""transaction 区間の BEGIN／COMMIT フェーズの別枠（設計 4.5.4・7.1）と、ガントの tx ラベルの重なり。"""
import hashlib
import json
import os
import re
import sys
import unittest
from xml.dom import minidom

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, ".."))

from tracelib import model, spans, svg_trace  # noqa: E402
from test_spans import SAMPLE, SPEC, by_label, make  # noqa: E402


def tx_trace(marks, span=(10.0, 50.0), calls=((30.0, 10.0),)):
    """transaction 区間 [span] 1 つ（id 1）と、その中の SQL・tx の印（(event, at_ms) の並び）を持つトレース（r1=100）。"""
    t = make([(1, None, span[0], span[1] - span[0], "Tx")], [(s, ms, 1) for s, ms in calls])
    t["spans"][0]["kind"] = "transaction"
    t["tx"] = [{"event": e, "at_ms": a} for e, a in marks]
    return t


def doc_schema2_without_marks():
    """schema 2・tx の印なし（変更前の出力の SHA-256 固定用）。"""
    t = make([(1, None, 10, 40, "A"), (2, 1, 20, 10, "B")], [(25, 5, 2)])
    return model.build_trace_json(SPEC, [t, t, t])


def doc_schema1_close_marks():
    """schema 1 で tx の印が近接するサンプル（変更前の出力の SHA-256 固定用）。"""
    with open(SAMPLE, encoding="utf-8") as f:
        raw = json.load(f)
    raw["tx"] = [{"event": "begin", "at_ms": a} for a in (49.0, 49.1, 49.2)] + [{"event": "commit", "at_ms": a} for a in (95.2, 95.3)]
    return model.build_trace_json(SPEC, [raw, raw, raw])


def check_identity(test, sv):
    """Σ php_self ＋ Σ（BEGIN＋COMMIT の別枠）＋ 区間の外 ＝ PHP 全体。"""
    test.assertAlmostEqual(sv["sum_php_self"] + sv["sum_tx_phase_ms"] + sv["outside_ms"], sv["php_total"], delta=0.05)


class TxPhaseComputeTest(unittest.TestCase):
    def test_phases_split_from_php_self(self):
        # 区間 [10,60]（self 50、SQL [30,40] を除いて php_self 40）。BEGIN は 12〜15、COMMIT は 55〜56
        t = tx_trace([("begin", 12), ("begin", 13), ("begin", 15), ("commit", 55), ("commit", 56)], span=(10, 60))
        sv = spans.compute(t)
        s = sv["spans"][0]
        self.assertAlmostEqual(s["begin_ms"], 3.0)
        self.assertAlmostEqual(s["commit_ms"], 1.0)
        self.assertAlmostEqual(s["php_self"], 36.0)  # 40 − 3 − 1
        self.assertAlmostEqual(sv["sum_tx_phase_ms"], 4.0)
        check_identity(self, sv)

    def test_calls_inside_phase_are_not_counted_as_php(self):
        # BEGIN フェーズ 12〜32 の途中に SQL [30,40] が一部かかる。フェーズの PHP だけの時間は 12〜30 の 18 ms
        t = tx_trace([("begin", 12), ("begin", 32), ("commit", 58)], span=(10, 60))
        s = spans.compute(t)["spans"][0]
        self.assertAlmostEqual(s["begin_ms"], 18.0)
        self.assertAlmostEqual(s["commit_ms"], 0.0)  # commit が 1 つだけ＝幅 0

    def test_without_marks_unchanged(self):
        sv = spans.compute(tx_trace([]))
        s = sv["spans"][0]
        self.assertEqual((s["begin_ms"], s["commit_ms"], sv["sum_tx_phase_ms"]), (0.0, 0.0, 0.0))
        self.assertAlmostEqual(s["php_self"], 30.0)  # 40 − 10
        check_identity(self, sv)

    def test_invalid_order_or_missing_marks_make_no_phase(self):
        cases = {
            "begin だけ": [("begin", 12), ("begin", 15)],
            "commit だけ": [("commit", 52), ("commit", 55)],
            "begin の前に commit": [("commit", 12), ("begin", 15), ("commit", 55)],
            "begin が commit の間にもある": [("begin", 12), ("commit", 20), ("begin", 25), ("commit", 55)],
            "rollback がある": [("begin", 12), ("rollback", 55)],
            "区間の外": [("begin", 70), ("commit", 80)],
            "最後の commit が区間の外": [("begin", 12), ("commit", 55), ("commit", 60)],
        }
        for name, marks in cases.items():
            with self.subTest(name):
                sv = spans.compute(tx_trace(marks, span=(10, 50)))
                s = sv["spans"][0]
                self.assertEqual((s["begin_ms"], s["commit_ms"]), (0.0, 0.0))
                self.assertAlmostEqual(s["php_self"], 30.0)

    def test_commit_mark_after_end_is_outside_so_no_phases(self):
        # 終点より後の印は区間の外（許容なし）で、どの区間にも付かない。COMMIT フェーズは区間内の印（49.5 の 1 つ）だけ＝幅 0
        t = tx_trace([("begin", 12), ("begin", 14), ("commit", 49.5), ("commit", 50.13)], span=(10, 50))
        s = spans.compute(t)["spans"][0]
        self.assertAlmostEqual(s["commit_ms"], 0.0)

    def test_commit_mark_at_end_is_inside(self):
        t = tx_trace([("begin", 12), ("begin", 14), ("commit", 49.5), ("commit", 50.0)], span=(10, 50))
        s = spans.compute(t)["spans"][0]
        self.assertAlmostEqual(s["commit_ms"], 0.5)

    def test_commit_mark_at_end_with_float_error_is_inside(self):
        # 実機（trace-04-album-list の traces[1]）: 22.04 + 8.97 は 31.009999999999998 で、印 31.01 が素の足し算の <= だと外れる
        t = tx_trace([("begin", 23.0), ("begin", 24.0), ("commit", 30.5), ("commit", 31.01)], span=(22.04, 31.01), calls=())
        t["spans"][0]["ms"] = 8.97
        s = spans.compute(t)["spans"][0]
        self.assertAlmostEqual(s["commit_ms"], 0.51)

    def test_phases_capped_by_php_self(self):
        t = tx_trace([("begin", 10), ("begin", 20), ("commit", 21), ("commit", 50)], span=(10, 50), calls=((22, 26),))
        s = spans.compute(t)["spans"][0]
        self.assertGreaterEqual(s["php_self"], 0.0)
        self.assertLessEqual(s["begin_ms"] + s["commit_ms"] + s["php_self"], s["self_ms"] + 1e-9)

    def test_notable_and_rank_use_php_self_without_phases(self):
        # php_self 40 のうち BEGIN が 39.5 → 残り 0.5 ms は要注意にならない。別枠だけの行も遅い区間に出る
        t = tx_trace([("begin", 10), ("begin", 49.5), ("commit", 49.6), ("commit", 49.7)], span=(10, 50), calls=())
        sv = spans.compute(t)
        s = sv["spans"][0]
        self.assertFalse(s["notable"])
        rows = spans.slow_rows(sv)
        self.assertEqual(len(rows), 1)
        self.assertGreater(rows[0]["begin_ms"], 39.0)
        self.assertFalse(rows[0]["notable"])


class TxLabelTest(unittest.TestCase):
    @staticmethod
    def intervals(labels):
        return [(x, x + svg_trace._tx_label_width(text), text) for x, text in labels]

    def assert_no_overlap(self, labels):
        iv = self.intervals(labels)
        for a, b in zip(iv, iv[1:]):
            self.assertLessEqual(a[1], b[0], (a, b))

    def test_close_same_kind_marks_merge(self):
        # 実機の trace-03 のように begin が 7 本、0.1〜1.5 ms 間隔で並ぶ（1 ms ≒ 1 px 前後）
        marks = [{"event": "begin", "at_ms": a} for a in (27.5, 29.11, 29.21, 30.51, 30.61, 32.05, 32.16)]
        marks += [{"event": "commit", "at_ms": a} for a in (54.55, 54.57, 54.71, 54.73, 54.89, 54.9, 55.06)]
        labels = svg_trace.tx_labels(marks, lambda ms: 380 + ms * 5.0)
        self.assert_no_overlap(labels)
        self.assertEqual([t for _, t in labels], ["tx begin ×7", "tx commit ×7"])

    def test_far_marks_keep_single_labels(self):
        marks = [{"event": "begin", "at_ms": 10}, {"event": "commit", "at_ms": 90}]
        labels = svg_trace.tx_labels(marks, lambda ms: 380 + ms * 5.0)
        self.assertEqual([t for _, t in labels], ["tx begin", "tx commit"])

    def test_different_kinds_overlapping_drops_later_label(self):
        marks = [{"event": "begin", "at_ms": 10}, {"event": "commit", "at_ms": 10.5}, {"event": "begin", "at_ms": 80}]
        labels = svg_trace.tx_labels(marks, lambda ms: 380 + ms * 5.0)
        self.assert_no_overlap(labels)
        self.assertEqual([t for _, t in labels], ["tx begin", "tx begin"])

    def test_rollback_label_wins_over_close_begin(self):
        marks = [{"event": "begin", "at_ms": 10}, {"event": "rollback", "at_ms": 10.5}, {"event": "begin", "at_ms": 80}]
        labels = svg_trace.tx_labels(marks, lambda ms: 380 + ms * 5.0)
        self.assert_no_overlap(labels)
        self.assertEqual([t for _, t in labels], ["tx rollback", "tx begin"])

    def test_right_edge_label_is_shifted_left_to_fit(self):
        marks = [{"event": "commit", "at_ms": 59.9}]
        (x, text), = svg_trace.tx_labels(marks, lambda ms: 380 + ms * 11.5)  # 印の x ≒ 1069
        self.assertLessEqual(x + svg_trace._tx_label_width(text), svg_trace.W - 20)
        self.assertLess(x, 380 + 59.9 * 11.5 + 3)  # 左へ寄っている

    def test_many_patterns_never_overlap(self):
        import random
        rnd = random.Random(7)
        for _ in range(200):
            n = rnd.randint(1, 40)
            at = sorted(rnd.uniform(0, 60) for _ in range(n))
            marks = [{"event": rnd.choice(["begin", "commit", "rollback"]), "at_ms": a} for a in at]
            labels = svg_trace.tx_labels(marks, lambda ms: 380 + ms * 10.0)
            self.assert_no_overlap(labels)
            for x, text in labels:
                self.assertLessEqual(x + svg_trace._tx_label_width(text), svg_trace.W - 20)

    def test_svg_keeps_all_lines_and_labels_do_not_overlap(self):
        t = tx_trace([("begin", 12 + i * 0.1) for i in range(7)] + [("commit", 48 + i * 0.1) for i in range(7)], span=(10, 50))
        s = svg_trace.trace_svg(model.build_trace_json(SPEC, [t, t, t]))
        minidom.parseString(s.encode("utf-8"))
        self.assertEqual(s.count('stroke="#7b4fa0" stroke-width="1.5"'), 14)  # 線は残る
        xs = []
        for m in re.finditer(r'<text x="([\d.]+)"[^>]*>(tx [^<]*)</text>', s):
            xs.append((float(m.group(1)), m.group(2)))
        self.assertEqual([t for _, t in xs], ["tx begin ×7", "tx commit ×7"])
        self.assert_no_overlap(xs)


class TxAssignTest(unittest.TestCase):
    def nested(self, marks):
        # 外側 Tx [10,60]、その子の内側 Tx [20,30]（どちらも transaction）
        t = make([(1, None, 10, 50, "Outer"), (2, 1, 20, 10, "Inner")], [])
        for sp in t["spans"]:
            sp["kind"] = "transaction"
        t["tx"] = [{"event": e, "at_ms": a} for e, a in marks]
        return by_label(spans.compute(t))

    def test_outer_commit_just_after_inner_end_belongs_to_outer(self):
        # 内側が 30 で終わった直後（0.2 ms）の外側の commit の印は、内側の外なので、含む外側に付く
        s = self.nested([("begin", 12), ("begin", 21), ("commit", 29), ("commit", 30.2), ("commit", 58)])
        self.assertAlmostEqual(s["Inner"]["commit_ms"], 0.0)  # 内側の commit の印は 29 の 1 つだけ（幅 0）
        self.assertGreater(s["Outer"]["commit_ms"], 27.0)  # 30.2〜58 は外側の COMMIT フェーズ

    def test_adjacent_next_span_mark_is_not_taken_by_previous(self):
        # A [10,20] の直後に B [20.1,40]（同じ深さ）。B の begin の印は 20.2（A の外、B が含む）
        t = make([(1, None, 10, 10, "A"), (2, None, 20.1, 19.9, "B")], [])
        for sp in t["spans"]:
            sp["kind"] = "transaction"
        t["tx"] = [{"event": e, "at_ms": a} for e, a in (("begin", 11), ("commit", 19), ("begin", 20.2), ("begin", 25), ("commit", 39))]
        s = by_label(spans.compute(t))
        self.assertAlmostEqual(s["A"]["begin_ms"], 0.0)
        self.assertAlmostEqual(s["B"]["begin_ms"], 4.8)  # 20.2〜25


class TxPhaseSvgTest(unittest.TestCase):
    def test_slow_table_shows_phases_and_note(self):
        t = tx_trace([("begin", 12), ("begin", 20), ("commit", 55), ("commit", 56)], span=(10, 60))
        s = svg_trace.trace_svg(model.build_trace_json(SPEC, [t, t, t]))
        minidom.parseString(s.encode("utf-8"))
        for w in (">BEGIN/COMMIT<", "8.0 / 1.0", "BEGIN/COMMIT 別枠 9.0", "PHP のロジックではありません"):
            self.assertIn(w, s)

    def test_slow_table_without_phase_keeps_old_width(self):
        s = svg_trace.trace_svg(doc_schema2_without_marks())
        self.assertNotIn(">BEGIN/COMMIT<", s)  # 列の見出し

    def test_schema2_without_marks_image_unchanged(self):
        # 変更前（この PR の前）の出力の SHA-256
        digest = hashlib.sha256(svg_trace.trace_svg(doc_schema2_without_marks()).encode("utf-8")).hexdigest()
        self.assertEqual(digest, "e0d4018b2b749888d19098e26bedc4b17b1d067bb4d30990c853bd75cb50d3ed")

    def test_schema1_close_marks_image_unchanged(self):
        digest = hashlib.sha256(svg_trace.trace_svg(doc_schema1_close_marks()).encode("utf-8")).hexdigest()
        self.assertEqual(digest, "352dcff6b0ed99a74247b1893f2f1cefe3d389af902571e18ddf18bd734647f8")

    def test_no_phase_image_has_no_phase_wording(self):
        s = svg_trace.trace_svg(model.build_trace_json(SPEC, [tx_trace([])] * 3))
        self.assertNotIn("PHP のロジックではありません", s)
        self.assertNotIn("別枠 ", s)


if __name__ == "__main__":
    unittest.main()
