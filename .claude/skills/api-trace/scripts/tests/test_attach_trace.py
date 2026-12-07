import os
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, ".."))
sys.path.insert(0, HERE)

import attach_trace as t  # noqa: E402
from tracelib import model, render  # noqa: E402
from test_trace import SPEC, trace  # noqa: E402

from lib import prbody  # noqa: E402


def cp(rc=0, out="", err=""):
    return subprocess.CompletedProcess([], rc, out, err)


class Fake:
    def __init__(self, body):
        self.body = body
        self.calls = []

    def __call__(self, args, **kw):
        self.calls.append(list(args))
        a = " ".join(args[:3])
        if a.startswith("git rev-parse"):
            return cp(out="/repo\n")
        if a.startswith("gh repo view"):
            return cp(out="o/r\n")
        if a.startswith("gh pr view"):
            return cp(out=self.body + "\n")
        if a.startswith("git ls-remote"):
            return cp(2)
        return cp()

    def ran(self, prefix):
        return any(" ".join(c).startswith(prefix) for c in self.calls)


def make_dir():
    d = tempfile.mkdtemp()
    doc = model.build_trace_json(SPEC, [trace(150), trace(100), trace(120)])
    render.write_json(os.path.join(d, "trace-01-player-me.json"), doc)
    render.write_json(os.path.join(d, "meta.json"), {"measured_at": "2026-12-07 10:00:00", "scenario": "basic",
                                                      "runs": 3, "warmup": 1, "git_branch": "b", "git_commit": "abc1234"})
    with open(os.path.join(d, "trace-01-player-me.png"), "wb") as f:
        f.write(b"x")
    return d


class AttachTraceTest(unittest.TestCase):
    def run_main(self, body, *extra):
        d = make_dir()
        fake = Fake(body)
        with mock.patch.object(t.latency_attach.subprocess, "run", fake), mock.patch("sys.stdout") as out:
            rc = t.main(["12", d, *extra])
        return rc, fake, d, "".join(c.args[0] for c in out.write.call_args_list if c.args)

    def test_dry_run_prints_and_does_not_push(self):
        rc, fake, _, out = self.run_main("元の本文", "--dry-run")
        self.assertEqual(rc, 0)
        self.assertIn(t.START, out)
        self.assertIn("screenshots/trace-pr-12", out)
        self.assertIn("trace/", out)
        self.assertIn("元の本文", out)
        self.assertFalse(fake.ran("git push"))
        self.assertFalse(fake.ran("gh pr edit"))

    def test_coexists_with_latency_markers(self):
        body = "前\n" + prbody.START + "\n応答時間の節\n" + prbody.END + "\n後"
        rc, fake, d, out = self.run_main(body, "--dry-run")
        self.assertIn("応答時間の節", out)
        self.assertEqual(out.count(prbody.START), 1)
        self.assertEqual(out.count(t.START), 1)

    def test_replace_does_not_duplicate_and_leaves_latency(self):
        sec = t.build_section({"measured_at": "x"}, [], "o/r", "b", "s", [])
        once = prbody.replace_section("a\n" + prbody.START + "L" + prbody.END, sec, t.START, t.END)
        twice = prbody.replace_section(once, sec, t.START, t.END)
        self.assertEqual(once, twice)
        self.assertIn(prbody.START + "L" + prbody.END, twice)

    def test_real_run_pushes_to_trace_branch(self):
        rc, fake, d, _ = self.run_main("本文")
        self.assertEqual(rc, 0)
        self.assertTrue(fake.ran("git push origin latency-tmp-screenshots-trace-pr-12:refs/heads/screenshots/trace-pr-12"))
        commit = next(c for c in fake.calls if c[:2] == ["git", "commit"])
        self.assertEqual(commit[-1], t.COMMIT_MESSAGE)
        self.assertTrue(fake.ran("gh pr edit 12"))
        self.assertTrue(os.path.exists(os.path.join(d, "pr-body.backup.md")))

    def test_broken_marker_stops(self):
        rc, fake, _, _ = self.run_main(t.START + "\nだけ")
        self.assertEqual(rc, 1)
        self.assertFalse(fake.ran("git push"))

    def test_permission_denied(self):
        d = make_dir()
        fake = Fake("x")
        orig = fake.__call__

        def f(args, **kw):
            if args[:2] == ["git", "push"]:
                return cp(1, err="remote: Permission to o/r.git denied")
            return orig(args, **kw)
        with mock.patch.object(t.latency_attach.subprocess, "run", f), mock.patch("sys.stderr"):
            self.assertEqual(t.main(["12", d]), 3)

    def test_section_has_table_and_image_url(self):
        d = make_dir()
        docs = t.load_docs(d)
        s = t.build_section({"scenario": "basic"}, docs, "o/r", "screenshots/trace-pr-1", "trace/x", t.image_files(d))
        self.assertIn("| player/me |", s)
        self.assertIn("https://github.com/o/r/blob/screenshots/trace-pr-1/trace/x/trace-01-player-me.png?raw=true", s)

    def test_no_images_errors(self):
        d = tempfile.mkdtemp()
        with mock.patch("sys.stderr"):
            self.assertEqual(t.main(["1", d]), 1)


if __name__ == "__main__":
    unittest.main()
