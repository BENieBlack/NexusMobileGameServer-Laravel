import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import unittest
from unittest import mock
from xml.dom import minidom

HERE = os.path.dirname(os.path.abspath(__file__))
SCRIPTS = os.path.join(HERE, "..")
sys.path.insert(0, SCRIPTS)

from tracelib import collect, model, paths, render, selection, svg_trace  # noqa: E402

paths.use_latency_lib()
from lib import client as clientlib  # noqa: E402
from lib import prbody  # noqa: E402

REPO = os.path.abspath(os.path.join(HERE, "..", "..", "..", "..", ".."))
SAMPLE = os.path.join(REPO, "api", "app", "Debug", "LatencyTrace", "sample-trace.json")
SAMPLE_SPANS = os.path.join(REPO, "api", "app", "Debug", "LatencyTrace", "sample-trace-spans.json")
README = os.path.join(REPO, "api", "app", "Debug", "LatencyTrace", "README.md")


def load_script(name, path):
    """trace.py は標準ライブラリの trace と同名なので、別名で読み込む。"""
    spec = importlib.util.spec_from_file_location(name, path)
    m = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(m)
    return m


def sample():
    with open(SAMPLE, encoding="utf-8") as f:
        return json.load(f)


def call(kind="sql", start=10.0, ms=1.0, label="select * from `t` where `id` = ?", caller="app/R.php:1", result=None,
         stack=None, connection="shard1"):
    return {"kind": kind, "start_ms": start, "ms": ms, "connection": connection, "label": label,
            "caller": caller, "stack": stack or [], "result": result}


def trace(total=100.0, calls=None):
    t = sample()
    t["total_ms"] = total
    t["calls"] = calls if calls is not None else t["calls"]
    return model.sanitize_trace(t)


SPEC = {"name": "player/me", "method": "POST", "path": "/api/player/me", "auth": True, "idempotent": True,
        "query": {}, "body": {}, "before": []}


class SanitizeTest(unittest.TestCase):
    def test_sample_is_valid(self):
        t = model.sanitize_trace(sample())
        self.assertEqual(len(t["calls"]), 4)
        self.assertEqual([s["kind"] for s in t["sections"]], list(model.SECTION_KINDS))

    def test_unknown_keys_dropped_and_values_not_kept(self):
        raw = sample()
        raw["authorization"] = "Bearer SECRET"
        raw["calls"][0]["bindings"] = ["secret-xyz"]
        raw["calls"][0]["parameters"] = ["v"]
        raw["calls"].append({"kind": "http", "label": "x"})  # 未知の kind
        t = model.sanitize_trace(raw)
        s = json.dumps(t)
        for w in ("SECRET", "secret-xyz", "bindings", "parameters", "authorization"):
            self.assertNotIn(w, s)
        self.assertEqual(len(t["calls"]), 4)

    def test_labels_scrubbed_again(self):
        raw = sample()
        raw["calls"][0].update(kind="sql", label="select * from `u` where `t` = 'abc.def.TOKEN' and id = 12345 and x = \"q\"")
        raw["calls"][1].update(kind="redis", label="GET throttle:ip:203.0.113.9:a1b2c3d4e5f6a7b8c9d0e1f2 user@example.com 123e4567-e89b-12d3-a456-426614174000")
        raw["calls"][2].update(label="mst:{db}:mst_item_exchange_rate_table:all")
        t = model.sanitize_trace(raw)
        s = json.dumps(t)
        for w in ("TOKEN", "12345", "203.0.113.9", "a1b2c3d4e5f6", "user@example.com", "123e4567"):
            self.assertNotIn(w, s)
        self.assertIn("`u`", t["calls"][0]["label"])
        self.assertEqual(t["calls"][2]["label"], "mst:{db}:mst_item_exchange_rate_table:all")
        self.assertEqual(t["calls"][3]["label"], sample()["calls"][3]["label"])

    def test_absolute_caller_dropped(self):
        raw = sample()
        raw["calls"][0]["caller"] = "/Users/someone/repo/app/X.php:1"  # private-info:allow（テスト入力の例示。実在のパスではない）
        raw["calls"][0]["stack"] = ["/var/www/html/app/Y.php:2", "app/Z.php:3"]
        t = model.sanitize_trace(raw)
        self.assertIsNone(t["calls"][0]["caller"])
        self.assertEqual(t["calls"][0]["stack"], ["app/Z.php:3"])

    def test_schema_mismatch_and_bad_shape(self):
        for bad in ({"schema": 0}, {"schema": "2"}, {"schema": True}, {}, [], None):
            with self.assertRaises(model.TraceFormatError):
                model.sanitize_trace(bad)

    def test_bad_numbers_and_control_chars(self):
        raw = sample()
        raw["calls"][0]["ms"] = "x"
        raw["calls"][0]["label"] = "a\x00b\x1fc"
        t = model.sanitize_trace(raw)
        self.assertEqual(t["calls"][0]["ms"], 0.0)
        self.assertEqual(t["calls"][0]["label"], "abc")


def sample_spans():
    with open(SAMPLE_SPANS, encoding="utf-8") as f:
        return json.load(f)


class SpansSchemaTest(unittest.TestCase):
    def test_schema1_unchanged(self):
        t = model.sanitize_trace(sample())
        self.assertEqual((t["schema"], t["spans"], t["spans_truncated"], t["warnings"]), (1, [], False, []))
        self.assertTrue(all(c["span"] is None for c in t["calls"]))

    def test_schema1_ignores_span_keys(self):
        raw = sample()
        raw["spans"] = [{"id": 1, "parent": None, "kind": "custom", "label": "A", "start_ms": 0, "ms": 1}]
        raw["calls"][0]["span"] = 1
        t = model.sanitize_trace(raw)
        self.assertEqual(t["spans"], [])
        self.assertIsNone(t["calls"][0]["span"])

    def test_schema2_read(self):
        t = model.sanitize_trace(sample_spans())
        self.assertEqual(t["schema"], 2)
        self.assertEqual([s["id"] for s in t["spans"]], [2, 3, 4])
        self.assertEqual([s["parent"] for s in t["spans"]], [None, 2, 3])
        self.assertEqual([c["span"] for c in t["calls"]], [None, 2, 4, 4])
        self.assertEqual(t["warnings"], [])
        self.assertFalse(t["spans_truncated"])
        self.assertEqual(len(t["calls"]), 4)

    def test_schema2_empty_spans(self):
        raw = sample_spans()
        raw["spans"] = []
        t = model.sanitize_trace(raw)
        self.assertEqual((t["schema"], t["spans"], t["warnings"]), (2, [], []))
        self.assertTrue(all(c["span"] is None for c in t["calls"]))
        raw.pop("spans")
        self.assertEqual(model.sanitize_trace(raw)["spans"], [])

    def test_invalid_spans_dropped_with_warning(self):
        def mut(f):
            raw = sample_spans()
            f(raw["spans"])
            return model.sanitize_trace(raw)
        cases = {
            "missing parent": lambda sp: sp[1].update(parent=99),
            "cycle": lambda sp: sp[0].update(parent=4),
            "self parent": lambda sp: sp[0].update(parent=2),
            "negative ms": lambda sp: sp[1].update(ms=-1.0),
            "negative start": lambda sp: sp[1].update(start_ms=-0.5),
            "non number": lambda sp: sp[1].update(ms="x"),
            "bool id": lambda sp: sp[1].update(id=True),
            "not ascending": lambda sp: sp.reverse(),
            "duplicate id": lambda sp: sp[2].update(id=3),
            "not an object": lambda sp: sp.append("x"),
        }
        for name, f in cases.items():
            t = mut(f)
            self.assertEqual(t["spans"], [], name)
            self.assertEqual(len(t["warnings"]), 1, name)
            self.assertTrue(all(c["span"] is None for c in t["calls"]), name)
            self.assertEqual(len(t["calls"]), 4, name)

    def test_huge_numbers_do_not_crash(self):
        raw = sample_spans()
        raw["spans"][1]["ms"] = 10 ** 400
        t = model.sanitize_trace(raw)
        self.assertEqual((t["spans"], len(t["warnings"])), ([], 1))
        raw = sample_spans()
        raw["calls"][0]["ms"] = 10 ** 400
        raw["total_ms"] = -(10 ** 400)
        raw["calls"][1]["start_ms"] = float("inf")
        t = model.sanitize_trace(raw)
        self.assertEqual((t["calls"][0]["ms"], t["total_ms"], t["calls"][1]["start_ms"]), (0.0, 0.0, 0.0))

    def test_label_newline_and_alias_rules(self):
        raw = sample_spans()
        specs = [("controller", "Foo\n"), ("controller", "Foo\r\nBar"), ("controller", "auth.token"),
                 ("middleware", "auth.token"), ("middleware", "sk-live-abcdefghijklmnop"),
                 ("middleware", "john.smith.mail.example.com"),
                 ("middleware", "auth"), ("middleware", "Foo\n")]
        raw["spans"] = [{"id": i + 1, "parent": None, "kind": k, "label": lb, "start_ms": float(i), "ms": 1.0}
                        for i, (k, lb) in enumerate(specs)]
        got = [s["label"] for s in model.sanitize_trace(raw)["spans"]]
        self.assertEqual(got, ["Foo", "FooBar", "auth…", "auth.token", "sk…", "john…", "auth", "Foo"])
        for g in got:
            self.assertFalse(any(c in g for c in "\n\r"))

    def test_build_schema1_keeps_old_keys_and_warnings(self):
        d = model.build_trace_json(SPEC, [trace(10), trace(20)])
        t = d["traces"][0]
        self.assertEqual(set(t), {"total_ms", "total_with_terminate_ms", "memory_peak_bytes", "truncated", "sections", "calls", "tx"})
        self.assertNotIn("span", t["calls"][0])
        raw = sample()
        raw["schema"] = 3
        t3 = model.sanitize_trace(raw)
        d = model.build_trace_json(SPEC, [t3])
        self.assertEqual((d["schema"], len(d["traces"][0]["warnings"])), (1, 1))
        d = model.build_trace_json(SPEC, [model.sanitize_trace(dict(sample_spans(), schema=3))])
        self.assertEqual(len(d["traces"][0]["warnings"]), 1)

    def test_spans_not_a_list(self):
        raw = sample_spans()
        raw["spans"] = {"id": 1}
        t = model.sanitize_trace(raw)
        self.assertEqual((t["spans"], len(t["warnings"])), ([], 1))

    def test_label_charset_normalized(self):
        raw = sample_spans()
        labels = ["/Users/someone/repo/app/X.php", "foo:123", "throttle:60,1", "C:\\Users\\x", "class@anonymous\x00/a",  # private-info:allow（テスト入力の例示。実在のパスではない）
                  "Domain\\Player\\User123456789012345678901234567890::x", "123e4567-e89b-12d3-a456-426614174000",
                  "{closure}", "(anonymous)", "auth.token", "Illuminate…", ""]
        raw["spans"] = [{"id": i + 1, "parent": None, "kind": "custom", "label": lb, "start_ms": float(i), "ms": 1.0}
                        for i, lb in enumerate(labels)]
        got = [s["label"] for s in model.sanitize_trace(raw)["spans"]]
        s = json.dumps(got)
        for w in ("/Users", "someone", "123", "throttle:", "e89b", "anonymous\\x"):
            self.assertNotIn(w, s)
        self.assertEqual(got[0], "…")
        self.assertEqual(got[1], "foo…")
        self.assertEqual(got[2], "throttle…")
        self.assertEqual(got[7:11], ["{closure}", "(anonymous)", "auth…", "Illuminate…"])
        self.assertEqual(got[11], "…")

    def test_unknown_span_keys_dropped_and_kind_falls_back(self):
        raw = sample_spans()
        raw["spans"][0].update(file="/Users/x/a.php", caller="app/A.php:1", args=["secret-xyz"], kind="future_kind")  # private-info:allow（テスト入力の例示。実在のパスではない）
        t = model.sanitize_trace(raw)
        self.assertEqual(set(t["spans"][0]), {"id", "parent", "kind", "label", "start_ms", "ms"})
        self.assertEqual(t["spans"][0]["kind"], "custom")
        for w in ("/Users", "secret-xyz", "app/A.php"):
            self.assertNotIn(w, json.dumps(t))

    def test_dangling_call_span_becomes_null(self):
        raw = sample_spans()
        raw["calls"][1]["span"] = 99
        raw["calls"][2]["span"] = "3"
        t = model.sanitize_trace(raw)
        self.assertEqual([c["span"] for c in t["calls"]], [None, None, None, 4])

    def test_span_limit_keeps_prefix(self):
        raw = sample_spans()
        raw["spans"] = [{"id": i, "parent": None, "kind": "custom", "label": "A", "start_ms": 0, "ms": 1}
                        for i in range(model.MAX_SPANS + 5)]
        t = model.sanitize_trace(raw)
        self.assertEqual(len(t["spans"]), model.MAX_SPANS)
        self.assertTrue(t["spans_truncated"])
        self.assertEqual(len(t["warnings"]), 1)

    def test_spans_truncated_flag_kept(self):
        raw = sample_spans()
        raw["spans_truncated"] = True
        self.assertTrue(model.sanitize_trace(raw)["spans_truncated"])

    def test_unknown_newer_schema_ignores_spans_with_warning(self):
        raw = sample_spans()
        raw["schema"] = 3
        t = model.sanitize_trace(raw)
        self.assertEqual((t["spans"], t["schema"]), ([], 1))
        self.assertEqual(len(t["warnings"]), 1)
        self.assertTrue(all(c["span"] is None for c in t["calls"]))
        self.assertEqual(len(t["calls"]), 4)

    def test_sanitize_absolute_path_and_values_in_schema2(self):
        raw = sample_spans()
        raw["calls"][0]["caller"] = "/Users/someone/repo/app/X.php:1"  # private-info:allow（テスト入力の例示。実在のパスではない）
        raw["calls"][0]["bindings"] = ["secret-xyz"]
        raw["calls"][3]["label"] = "select * from `t` where `id` = 12345"
        t = model.sanitize_trace(raw)
        self.assertIsNone(t["calls"][0]["caller"])
        s = json.dumps(t)
        for w in ("secret-xyz", "12345", "/Users"):
            self.assertNotIn(w, s)

    def test_build_and_load_roundtrip(self):
        t2 = model.sanitize_trace(sample_spans())
        d = model.build_trace_json(SPEC, [t2, trace(100)])
        self.assertEqual(d["schema"], 2)
        again = model.load_trace_json(json.loads(json.dumps(d)))
        self.assertEqual(again["schema"], 2)
        self.assertEqual(len(again["traces"][0]["spans"]), 3)
        self.assertEqual(again["traces"][1]["spans"], [])
        v3 = json.loads(json.dumps(d))
        v3["schema"] = 3
        got = model.load_trace_json(v3)
        self.assertEqual(got["schema"], 1)
        self.assertEqual(got["traces"][0]["spans"], [])
        self.assertTrue(got["traces"][0]["warnings"])

    def test_sample_spans_fixed(self):
        s = sample_spans()
        self.assertEqual(s["schema"], 2)
        self.assertEqual(list(s)[:6], ["schema", "total_ms", "total_with_terminate_ms", "memory_peak_bytes", "truncated", "spans_truncated"])
        self.assertEqual(set(s) - set(sample()), {"spans_truncated", "spans"})
        base = sample()
        for k in base:
            if k not in ("schema", "calls"):
                self.assertEqual(s[k], base[k], k)
        self.assertEqual([{k: v for k, v in c.items() if k != "span"} for c in s["calls"]], base["calls"])
        for sp in s["spans"]:
            self.assertEqual(list(sp), ["id", "parent", "kind", "label", "start_ms", "ms"])
        self.assertEqual([sp["kind"] for sp in s["spans"]], ["controller", "usecase", "transaction"])
        text = json.dumps(s)
        self.assertNotIn("/Users", text)

    def test_readme_schema2_section_matches_sample(self):
        with open(README, encoding="utf-8") as f:
            text = f.read()
        self.assertIn("## JSON スキーマ（schema 2", text)
        sec = text.split("## JSON スキーマ（schema 2", 1)[1]
        s = sample_spans()
        for key in ("schema", "spans_truncated", "spans[]", "calls[].span"):
            self.assertIn("| `%s` |" % key, sec)
        self.assertIn("{id, parent, kind, label, start_ms, ms}", sec)
        self.assertEqual(list(s["spans"][0]), ["id", "parent", "kind", "label", "start_ms", "ms"])
        for k in s["spans"][0]:
            self.assertIn(k, sec.split("{id, parent, kind, label, start_ms, ms}")[0] + "{id, parent, kind, label, start_ms, ms}")
        for kind in model.SPAN_KINDS:
            self.assertIn(kind, sec)
        self.assertIn("sample-trace-spans.json", sec)


class RepresentativeTest(unittest.TestCase):
    def test_median_run(self):
        ts = [trace(150), trace(100), trace(120)]
        self.assertEqual(model.representative_index(ts), 2)

    def test_even_picks_faster_middle(self):
        ts = [trace(10), trace(20), trace(30), trace(40)]
        self.assertEqual(model.representative_index(ts), 1)

    def test_single(self):
        self.assertEqual(model.representative_index([trace(5)]), 0)

    def test_build_trace_json(self):
        d = model.build_trace_json(SPEC, [trace(150), trace(100), trace(120)])
        self.assertEqual((d["schema"], d["runs"], d["representative"]), (1, 3, 2))
        self.assertEqual(set(d), {"schema", "name", "method", "path", "runs", "representative", "traces"})
        again = model.load_trace_json(json.loads(json.dumps(d)))
        self.assertEqual(again["representative"], 2)


class GroupTest(unittest.TestCase):
    def test_consecutive_same_call_is_bundled(self):
        calls = [call(start=10 + i, ms=2.0) for i in range(6)] + [call(kind="redis", start=30, label="GET x")]
        g = model.group_calls(calls)
        self.assertEqual(len(g), 2)
        self.assertEqual((g[0]["count"], g[0]["ms"], g[0]["start_ms"]), (6, 12.0, 10.0))

    def test_not_consecutive_or_other_caller_not_bundled(self):
        calls = [call(), call(label="other"), call(), call(caller="app/Other.php:9")]
        self.assertEqual(len(model.group_calls(calls)), 4)

    def test_hit_miss_counts(self):
        g = model.group_calls([call("master_cache", result="miss", label="m"), call("master_cache", result="hit", label="m")])
        self.assertEqual((g[0]["misses"], g[0]["hits"], g[0]["result"]), (1, 1, "mixed"))

    def test_top_n_and_rest(self):
        groups = model.group_calls([call(start=i * 3, ms=float(i), label="q%d" % i) for i in range(1, 41)])
        by_time, by_ms, rest = model.top_groups(groups, 30)
        self.assertEqual(len(by_time), 30)
        self.assertEqual(by_ms[0]["ms"], 40.0)
        self.assertEqual([g["start_ms"] for g in by_time], sorted(g["start_ms"] for g in by_time))
        self.assertEqual((rest["groups"], rest["count"], rest["ms"]), (10, 10, 55.0))

    def test_metrics_excludes_terminate_calls_from_subtraction(self):
        t = trace(10.0, [call(ms=5.0, start=11.0)])
        t["sections"][0]["end_ms"] = 2.0
        m = model.metrics(t)
        self.assertEqual(m["sql"]["count"], 1)
        self.assertEqual(m["sql"]["ms"], 5.0)
        self.assertAlmostEqual(m["php_ms"], 10.0)
        self.assertAlmostEqual(m["other_ms"], 8.0)

    def test_metrics(self):
        t = trace(100.0, [call(ms=10, start=30), call("redis", ms=2, start=25, result="miss", label="GET a"),
                          call("master_cache", ms=1, start=40, result="miss", label="mst:x")])
        m = model.metrics(t)
        self.assertEqual((m["sql"]["count"], m["redis"]["misses"], m["master"]["misses"]), (1, 1, 1))
        self.assertAlmostEqual(m["php_ms"], 87.0)
        self.assertAlmostEqual(m["other_ms"], 100.0 - 21.4 - 13.0)


class SvgTest(unittest.TestCase):
    def doc(self, calls=None):
        ts = [trace(150, calls), trace(100, calls), trace(120, calls)]
        return model.build_trace_json(SPEC, ts)

    def parse(self, s):
        return minidom.parseString(s.encode("utf-8"))

    def test_sample_renders_valid_xml(self):
        s = svg_trace.trace_svg(self.doc())
        self.parse(s)
        for w in ("player/me", "処理の流れ", "後処理", "mst:{db}:mst_item:all", "クライアントから見える時間ではありません"):
            self.assertIn(w, s)

    def test_n_plus_one_shows_times_n_and_rest(self):
        calls = [call(start=30 + i, ms=1.0) for i in range(8)]
        calls += [call(start=100 + i, ms=0.1 + i / 100.0, label="select * from `tbl%d`" % i) for i in range(40)]
        s = svg_trace.trace_svg(self.doc(calls))
        self.parse(s)
        self.assertIn("×8", s)
        self.assertIn("残り", s)
        self.assertLessEqual(int(self.parse(s).documentElement.getAttribute("height")), svg_trace.MAX_H)

    def test_zero_calls_note(self):
        s = svg_trace.trace_svg(self.doc([]))
        self.parse(s)
        self.assertIn("呼び出しの記録なし", s)
        self.assertNotIn("呼び出しの記録なし", svg_trace.trace_svg(self.doc()))

    def test_zero_calls_truncated_has_no_note(self):
        t = trace(100, [])
        t["truncated"] = True
        s = svg_trace.trace_svg(model.build_trace_json(SPEC, [t, t, t]))
        self.assertNotIn("呼び出しの記録なし", s)
        self.assertIn("truncated", s)

    def test_escapes_and_japanese(self):
        calls = [call(label="select `<b>` & x from `日本語` where a < ?")]
        s = svg_trace.trace_svg(self.doc(calls))
        self.parse(s)
        self.assertNotIn("<b>", s)
        self.assertIn("&lt;b&gt;", s)

    def test_no_secret_or_absolute_path(self):
        raw = sample()
        raw["calls"][0]["bindings"] = ["secret-xyz"]
        raw["calls"][1]["caller"] = "/Users/someone/app/X.php:1"  # private-info:allow（テスト入力の例示。実在のパスではない）
        ts = [model.sanitize_trace(raw)] * 3
        s = svg_trace.trace_svg(model.build_trace_json(SPEC, ts))
        for w in ("secret-xyz", "/Users/", "Bearer", "127.0.0.1", "localhost"):
            self.assertNotIn(w, s)

    def test_threshold_lines_only_with_latency(self):
        plain = svg_trace.trace_svg(self.doc())
        self.assertNotIn("警告線", plain)
        self.assertNotIn("api-latency の判定", plain)
        s = svg_trace.trace_svg(self.doc(), {"verdict": "注意", "warn_ms": 200.0, "slow_ms": 500.0, "mean": 210.0})
        self.parse(s)
        for w in ("警告線 200 ms", "遅い線 500 ms", "api-latency の判定: 注意"):
            self.assertIn(w, s)

    def test_card_subtitles_fit_card_width(self):
        for k, v in svg_trace.CARD_SUBS.items():
            self.assertLessEqual(svg_trace._units(v), svg_trace.CARD_SUB_MAX_UNITS, k)
        # 全カード（外れ N の副題を含む）が、幅 168 px のカードの内側（約 148 px）に収まる見積もり
        self.assertLessEqual(svg_trace.CARD_SUB_MAX_UNITS * 5.5, 168 - 10 - 10)
        s = svg_trace.trace_svg(self.doc())
        self.assertIn(svg_trace.CARD_SUBS["php"], s)

    def test_fit(self):
        self.assertEqual(svg_trace.fit("abc", 10), "abc")
        self.assertTrue(svg_trace.fit("a" * 50, 10).endswith("…"))
        self.assertTrue(svg_trace.fit("a/b/" + "c" * 50 + ".php:1", 12, keep_tail=True).startswith("…"))
        self.assertLessEqual(svg_trace._units(svg_trace.fit("日本語" * 20, 10)), 10)

    def test_render_one_without_chrome_leaves_svg(self):
        d = tempfile.mkdtemp()
        name = render.render_one(self.doc(), d, "trace-01-x", chrome=None)
        self.assertEqual(name, "trace-01-x.svg")
        self.assertTrue(os.path.exists(os.path.join(d, name)))


class SelectionTest(unittest.TestCase):
    APIS = [{"name": n} for n in ("auth/login", "player/me", "friend/list")]
    RES = {"apis": [{"name": "auth/login", "verdict": "良好"}, {"name": "player/me", "verdict": "注意"},
                    {"name": "friend/list", "verdict": "遅い"}], "thresholds": {"warn_ms": 200, "slow_ms": 500}}

    def names(self, **kw):
        return [a["name"] for a in selection.select_apis(self.APIS, **kw)]

    def test_nothing_specified_errors(self):
        with self.assertRaises(selection.SelectionError):
            selection.select_apis(self.APIS)

    def test_only(self):
        self.assertEqual(self.names(only=["friend/list", "auth/login"]), ["auth/login", "friend/list"])
        with self.assertRaises(selection.SelectionError):
            selection.select_apis(self.APIS, only=["nope"])

    def test_from_result_warn_and_slow_only(self):
        self.assertEqual(self.names(result=self.RES), ["player/me", "friend/list"])
        self.assertEqual(self.names(result=self.RES, include_good=True), ["auth/login", "player/me", "friend/list"])

    def test_from_result_and_only_intersect(self):
        self.assertEqual(self.names(result=self.RES, only=["friend/list", "auth/login"]), ["friend/list"])

    def test_all_and_empty(self):
        self.assertEqual(len(self.names(all_apis=True)), 3)
        with self.assertRaises(selection.SelectionError):
            selection.select_apis(self.APIS, result={"apis": [{"name": "auth/login", "verdict": "良好"}]})

    def test_load_result_and_info(self):
        d = tempfile.mkdtemp()
        with open(os.path.join(d, "result.json"), "w", encoding="utf-8") as f:
            json.dump(self.RES, f)
        info = selection.latency_info(selection.load_result(d))
        self.assertEqual(info["player/me"]["warn_ms"], 200)
        with self.assertRaises(selection.SelectionError):
            selection.load_result(tempfile.mkdtemp())


class FakeClient:
    """Client の差し替え。ネットワークは使わない。"""
    platform = "Apple"
    token = "T"

    def __init__(self, traces, get_404_first=0, with_id=True):
        self.traces = list(traces)
        self.sent = []
        self.get_404 = get_404_first
        self.with_id = with_id
        self.n = 0

    def call(self, spec):
        self.sent.append(("warm", spec["path"], None))
        return True, 200, 1.0

    def raw_with_headers(self, method, path, query=None, body_text=None, headers=None):
        self.sent.append((method, path, dict(headers or {}), body_text))
        if path == collect.GET_PATH:
            if self.get_404 > 0:
                self.get_404 -= 1
                return 404, {"message": "no"}, 1.0, {}
            tid = json.loads(body_text)["trace_id"]
            return 200, self.traces[int(tid.split("-")[0], 16) - 1], 1.0, {}
        self.n += 1
        h = {"x-latency-trace-id": "%08x-0000-4000-8000-000000000000" % self.n} if self.with_id else {}
        return 200, {"ok": 1}, 5.0, h


class CollectTest(unittest.TestCase):
    def test_measure_api(self):
        raws = [dict(sample(), total_ms=t) for t in (150.0, 100.0, 120.0)]
        c = FakeClient(raws)
        ts = collect.measure_api(c, SPEC, runs=3, warmup=1, sleep=lambda s: None)
        self.assertEqual([t["total_ms"] for t in ts], [150.0, 100.0, 120.0])
        self.assertEqual(sum(1 for s in c.sent if s[0] == "warm"), 1)
        calls = [s for s in c.sent if s[1] == SPEC["path"] and s[0] != "warm"]
        self.assertEqual(len(calls), 3)
        for s in calls:
            self.assertEqual(s[2]["X-Latency-Trace"], "1")
            self.assertIn("X-Unique-Request-Identifier", s[2])
        self.assertEqual(len({s[2]["X-Unique-Request-Identifier"] for s in calls}), 3)
        gets = [s for s in c.sent if s[1] == collect.GET_PATH]
        self.assertTrue(all("Authorization" not in s[2] for s in gets))

    def test_retry_on_404(self):
        c = FakeClient([sample()], get_404_first=2)
        sleeps = []
        collect.call_traced(c, SPEC, sleep=sleeps.append)
        self.assertEqual(sleeps, [0.1, 0.1])

    def test_gives_up_after_retries(self):
        c = FakeClient([sample()], get_404_first=99)
        with self.assertRaises(collect.TraceUnavailable):
            collect.call_traced(c, SPEC, sleep=lambda s: None)

    def test_no_trace_id_header(self):
        with self.assertRaises(collect.TraceUnavailable) as cm:
            collect.call_traced(FakeClient([sample()], with_id=False), SPEC)
        self.assertIn("APP_ENV", str(cm.exception))

    def test_non_uuid_id_rejected(self):
        c = FakeClient([sample()])
        c.raw_with_headers = lambda *a, **k: (200, {}, 1.0, {"x-latency-trace-id": "../../etc"})
        with self.assertRaises(collect.TraceUnavailable):
            collect.call_traced(c, SPEC)

    def test_real_client_headers_lowercased(self):
        self.assertTrue(hasattr(clientlib.Client, "raw_with_headers"))


class RunTest(unittest.TestCase):
    """CLI 全体（fake の Client）。"""

    def test_main_writes_files_and_dry_run(self):
        cli = importlib.import_module("tracelib.cli")
        out = tempfile.mkdtemp()
        raws = [dict(sample(), total_ms=t) for t in (150.0, 100.0, 120.0)]
        fake = FakeClient(raws)
        fake.close = lambda: None
        with mock.patch.object(cli.authlib, "find_client_secret", return_value="s"), \
                mock.patch.object(cli.clientlib, "Client", return_value=fake), \
                mock.patch.object(cli.latency_measure, "sign_up", lambda c, s: None), \
                mock.patch.object(cli.images, "find_chrome", return_value=None), \
                mock.patch("sys.stdout"), mock.patch("sys.stderr"):
            rc = cli.main(["--only", "player/me", "--output", out])
        self.assertEqual(rc, 0)
        stamp = os.listdir(out)[0]
        files = sorted(os.listdir(os.path.join(out, stamp)))
        self.assertEqual(files, ["meta.json", "trace-01-player-me.json", "trace-01-player-me.svg"])

    def test_dry_run_calls_nothing(self):
        cli = importlib.import_module("tracelib.cli")
        with mock.patch.object(cli.clientlib, "Client", side_effect=AssertionError("呼ばない")), mock.patch("sys.stdout"):
            self.assertEqual(cli.main(["--only", "player/me", "--dry-run"]), 0)

    def test_no_target_is_error_and_non_localhost_refused(self):
        cli = importlib.import_module("tracelib.cli")
        with mock.patch("sys.stderr"):
            self.assertEqual(cli.main([]), 2)
            self.assertEqual(cli.main(["--all", "--base-url", "http://example.com"]), 2)


class IsolatedTest(unittest.TestCase):
    def test_runs_with_isolated_python(self):
        """python3 -I（script の dir が sys.path に入らない）でも import・--help が動く。"""
        p = subprocess.run([sys.executable, "-I", os.path.join(SCRIPTS, "trace.py"), "--help"], capture_output=True, text=True)
        self.assertEqual(p.returncode, 0, p.stderr)
        self.assertIn("--from-result", p.stdout)
        p = subprocess.run([sys.executable, "-I", os.path.join(SCRIPTS, "attach_trace.py"), "--help"], capture_output=True, text=True)
        self.assertEqual(p.returncode, 0, p.stderr)

    def test_latency_import_available(self):
        for n in ("client", "svg", "images", "prbody", "auth", "safety", "scenario"):
            self.assertTrue(os.path.exists(os.path.join(paths.LATENCY_SCRIPTS, "lib", n + ".py")))
        self.assertTrue(callable(prbody.replace_section))


if __name__ == "__main__":
    unittest.main()
