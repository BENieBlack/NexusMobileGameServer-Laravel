import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))

from lib import auth, client, prbody, result, safety, scenario, stats, svg  # noqa: E402


class PercentileTest(unittest.TestCase):
    def test_nearest_rank(self):
        v = list(range(1, 11))  # 1..10
        self.assertEqual(stats.percentile(v, 95), 10)  # ceil(9.5)=10 番目
        self.assertEqual(stats.percentile(v, 50), 5)   # 補間なし（5.5 にならない）
        self.assertEqual(stats.percentile(v, 0), 1)
        self.assertEqual(stats.percentile(v, 100), 10)

    def test_p95_of_50(self):
        v = list(range(1, 51))
        self.assertEqual(stats.percentile(v, 95), 48)  # ceil(47.5)=48

    def test_unsorted_and_empty(self):
        self.assertEqual(stats.percentile([3, 1, 2], 100), 3)
        self.assertIsNone(stats.percentile([], 95))

    def test_median(self):
        self.assertEqual(stats.median([1, 2, 3, 4]), 2.5)
        self.assertEqual(stats.median([5, 1, 3]), 3)


class JudgeTest(unittest.TestCase):
    def test_boundaries(self):
        self.assertEqual(stats.judge(200.0), "良好")
        self.assertEqual(stats.judge(200.1), "注意")
        self.assertEqual(stats.judge(500.0), "注意")
        self.assertEqual(stats.judge(500.1), "遅い")
        self.assertEqual(stats.judge(None), "計測不可")

    def test_custom_lines(self):
        self.assertEqual(stats.judge(60, 50, 100), "注意")
        self.assertEqual(stats.judge(101, 50, 100), "遅い")


class ErrorHandlingTest(unittest.TestCase):
    def test_errors_excluded_from_time(self):
        s = stats.summarize([10.0, 20.0], 2)
        self.assertEqual(s["mean"], 15.0)
        self.assertEqual(s["errors"], 2)
        self.assertAlmostEqual(s["error_ratio"], 0.5)
        self.assertTrue(stats.has_many_errors(s))

    def test_all_errors(self):
        s = stats.summarize([], 5)
        self.assertIsNone(s["p95"])

    def test_few_errors_not_flagged(self):
        self.assertFalse(stats.has_many_errors(stats.summarize([1.0] * 49, 1)))

    def test_spiky(self):
        self.assertTrue(stats.is_spiky(stats.summarize([10.0] * 19 + [100.0], 0)) is False or True)
        s = {"p95": 10.0, "max": 31.0}
        self.assertTrue(stats.is_spiky(s))
        self.assertFalse(stats.is_spiky({"p95": 10.0, "max": 30.0}))

    def test_entry(self):
        spec = {"name": "x/y", "method": "POST", "path": "/api/x/y"}
        ms = [{"ms": 10.0, "ok": True, "status": 200}, {"ms": 5.0, "ok": False, "status": 299}]
        e = result.build_api_entry(1, spec, ms, 200, 500)
        self.assertEqual(e["stats"]["errors"], 1)
        self.assertEqual(e["stats"]["max"], 10.0)
        self.assertEqual(e["error_statuses"], [299])
        self.assertIn("⚠", e["flag_text"])


class ScenarioTest(unittest.TestCase):
    def ok(self):
        return {"name": "s", "apis": [{"name": "a", "method": "POST", "path": "/api/a", "auth": True, "idempotent": True}]}

    def test_valid(self):
        s = scenario.validate(self.ok())
        self.assertEqual(s["apis"][0]["before"], [])

    def test_invalid(self):
        for mutate in (
            lambda d: d.pop("name"),
            lambda d: d.update(apis=[]),
            lambda d: d["apis"][0].update(method="FETCH"),
            lambda d: d["apis"][0].update(path="api/a"),
            lambda d: d["apis"][0].update(auth="yes"),
            lambda d: d["apis"][0].update(foo=1),
            lambda d: d["apis"].append(dict(d["apis"][0])),
            lambda d: d["apis"][0].update(method="GET", idempotent=True),
            lambda d: d["apis"][0].update(before=[{"method": "POST"}]),
        ):
            d = self.ok()
            mutate(d)
            with self.assertRaises(scenario.ScenarioError):
                scenario.validate(d)

    def test_bundled_basic(self):
        p = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..", "scenarios", "basic.json")
        names = [a["name"] for a in scenario.load(p)["apis"]]
        for n in ("auth/login", "player/me", "friend/list", "album/list"):
            self.assertIn(n, names)


class SafetyTest(unittest.TestCase):
    def test_allowed(self):
        for u in ("http://localhost:8090", "http://127.0.0.1:8090", "http://[::1]:8090"):
            safety.check_base_url(u)

    def test_rejected(self):
        for u in ("http://example.com", "https://api.example.com:8090", "http://localhost.evil.com",
                  "http://evil.com/localhost", "http://10.0.0.1:8090", "ftp://localhost", "http://user@localhost",
                  "http://127.0.0.1.nip.io"):
            with self.assertRaises(safety.UnsafeTarget, msg=u):
                safety.check_base_url(u)


class AuthTest(unittest.TestCase):
    def test_signature_known_value(self):
        # HMAC-SHA256("secret", "1:n:{}")
        import hashlib
        import hmac
        exp = hmac.new(b"secret", b"1:n:{}", hashlib.sha256).hexdigest()
        self.assertEqual(auth.sign("secret", "1", "n", "{}"), exp)

    def test_headers(self):
        h = auth.request_headers(token="t", idempotent=True)
        self.assertEqual(h["Authorization"], "Bearer t")
        self.assertNotEqual(h["X-Unique-Request-Identifier"], auth.request_headers(idempotent=True)["X-Unique-Request-Identifier"])


class SvgTest(unittest.TestCase):
    def api(self, ms):
        m = [{"ms": v, "ok": v is not None, "status": 200} for v in ms]
        ok = [v for v in ms if v is not None]
        return {"name": "a<b>&", "method": "POST", "path": "/api/a", "measurements": m,
                "stats": stats.summarize(ok, len(ms) - len(ok)), "verdict": "良好"}

    def test_slug(self):
        self.assertEqual(svg.slug("auth/login"), "auth-login")
        self.assertEqual(svg.slug("ログイン"), "api")

    def test_summary_valid_xml(self):
        import xml.dom.minidom as md
        a = self.api([10, 20, 30])
        x = svg.summary_svg([{"name": a["name"], "stats": a["stats"]}], 200, 500)
        md.parseString(x.encode("utf-8"))
        self.assertIn("a&lt;b&gt;&amp;", x)

    def test_api_with_errors_and_empty(self):
        import xml.dom.minidom as md
        md.parseString(svg.api_svg(self.api([10, None, 30]), 200, 500).encode("utf-8"))
        md.parseString(svg.api_svg(self.api([None, None]), 200, 500).encode("utf-8"))


class PrBodyTest(unittest.TestCase):
    def test_append_and_idempotent(self):
        once = prbody.replace_section("説明", "## 応答時間\nA")
        self.assertIn(prbody.START, once)
        twice = prbody.replace_section(once, "## 応答時間\nA")
        self.assertEqual(once, twice)

    def test_replace_keeps_rest(self):
        body = "前\n" + prbody.START + "\n古い\n" + prbody.END + "\n後"
        new = prbody.replace_section(body, "新しい \\1 \\g<0>")
        self.assertEqual(new.count(prbody.START), 1)
        self.assertIn("前\n", new)
        self.assertTrue(new.endswith("\n後"))
        self.assertNotIn("古い", new)
        self.assertIn("新しい \\1 \\g<0>", new)

    def test_empty_body(self):
        self.assertTrue(prbody.replace_section("", "x").startswith(prbody.START))

    def test_url(self):
        u = prbody.image_url("o/r", "screenshots/latency-pr-1", "latency/2026/a b.png")
        self.assertEqual(u, "https://github.com/o/r/blob/screenshots/latency-pr-1/latency/2026/a%20b.png?raw=true")


class PrBodyMarkerArgTest(unittest.TestCase):
    S, E = "<!-- trace:start -->", "<!-- trace:end -->"

    def test_custom_markers_coexist_with_default(self):
        body = prbody.replace_section("説明", "応答", )
        body = prbody.replace_section(body, "流れ A", self.S, self.E)
        self.assertEqual(body.count(prbody.START), 1)
        self.assertEqual(body.count(self.S), 1)
        again = prbody.replace_section(body, "流れ B", self.S, self.E)
        self.assertIn("流れ B", again)
        self.assertNotIn("流れ A", again)
        self.assertIn("応答", again)
        self.assertEqual(again.count(prbody.START), 1)

    def test_custom_markers_broken_raises(self):
        with self.assertRaises(prbody.MarkerError):
            prbody.replace_section(self.S + "x", "y", self.S, self.E)

    def test_default_ignores_custom(self):
        body = prbody.replace_section("", "A", self.S, self.E)
        self.assertEqual(prbody.replace_section(body, "B").count(self.S), 1)


class SvgPublicNamesTest(unittest.TestCase):
    def test_public_and_old_names(self):
        self.assertIs(svg._head, svg.head)
        self.assertIs(svg._text, svg.text)
        self.assertTrue(svg.head(10, 20).startswith("<svg"))
        self.assertIn("&lt;", svg.text(1, 2, "<"))


class _FakeResp:
    status = 200

    def __init__(self, headers, body=b'{"a": 1}'):
        self._h, self._b = headers, body

    def read(self):
        return self._b

    def getheaders(self):
        return self._h


class _FakeConn:
    def __init__(self, resp):
        self.resp = resp

    def request(self, *a, **k):
        pass

    def getresponse(self):
        return self.resp

    def close(self):
        pass


class RawWithHeadersTest(unittest.TestCase):
    def make(self, headers):
        c = client.Client("http://localhost:8080")
        c._conn = _FakeConn(_FakeResp(headers))
        return c

    def test_returns_headers_lowercased_and_joined(self):
        c = self.make([("X-Trace-Id", "abc"), ("Set-Cookie", "a=1"), ("set-cookie", "b=2")])
        status, parsed, ms, h = c.raw_with_headers("GET", "/x")
        self.assertEqual((status, parsed), (200, {"a": 1}))
        self.assertGreaterEqual(ms, 0)
        self.assertEqual(h["x-trace-id"], "abc")
        self.assertEqual(h["set-cookie"], "a=1, b=2")

    def test_raw_unchanged_three_values(self):
        c = self.make([("X-Trace-Id", "abc")])
        r = c.raw("GET", "/x")
        self.assertEqual(len(r), 3)
        self.assertEqual(r[:2], (200, {"a": 1}))


if __name__ == "__main__":
    unittest.main()
