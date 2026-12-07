import os
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))

import attach_to_pr as a  # noqa: E402
from lib import prbody  # noqa: E402


def cp(rc=0, out="", err=""):
    return subprocess.CompletedProcess([], rc, out, err)


class Recorder:
    """subprocess.run の差し替え。コマンドの先頭 2 語で返り値を決める。"""

    def __init__(self, responses):
        self.responses = responses
        self.calls = []

    def __call__(self, args, **kw):
        self.calls.append(list(args))
        key = " ".join(args[:2])
        for k, v in self.responses.items():
            if key.startswith(k):
                return v
        return cp()

    def ran(self, prefix):
        return any(" ".join(c).startswith(prefix) for c in self.calls)


class PushImagesTest(unittest.TestCase):
    def setUp(self):
        self.d = tempfile.mkdtemp()
        with open(os.path.join(self.d, "summary.png"), "wb") as f:
            f.write(b"x")

    def push(self, rec):
        with mock.patch.object(a.subprocess, "run", rec):
            a.push_images("/repo", "screenshots/latency-pr-1", "latency/x", self.d, ["summary.png"])

    def test_new_branch_and_cleanup(self):
        rec = Recorder({"git ls-remote": cp(2)})
        self.push(rec)
        self.assertTrue(rec.ran("git checkout --orphan"))
        self.assertTrue(rec.ran("git push origin"))
        self.assertTrue(rec.ran("git worktree remove"))
        self.assertTrue(rec.ran("git branch -D"))

    def commit_args(self, rec):
        return next(c for c in rec.calls if c[:2] == ["git", "commit"])

    def test_commit_message_default_unchanged(self):
        rec = Recorder({"git ls-remote": cp(2)})
        self.push(rec)
        self.assertEqual(self.commit_args(rec)[-1], "docs: 応答時間の画像を追加する")

    def test_commit_message_argument(self):
        rec = Recorder({"git ls-remote": cp(2)})
        with mock.patch.object(a.subprocess, "run", rec):
            a.push_images("/repo", "screenshots/x", "trace/x", self.d, ["summary.png"], commit_message="docs: 別の文")
        self.assertEqual(self.commit_args(rec)[-1], "docs: 別の文")

    def test_existing_branch(self):
        rec = Recorder({"git ls-remote": cp(0)})
        self.push(rec)
        self.assertTrue(rec.ran("git fetch"))
        self.assertFalse(rec.ran("git checkout --orphan"))

    def test_ls_remote_failure_stops(self):
        rec = Recorder({"git ls-remote": cp(128, err="fatal: unable to access: Could not resolve host")})
        with self.assertRaises(RuntimeError):
            self.push(rec)
        self.assertFalse(rec.ran("git push"))
        self.assertFalse(rec.ran("git worktree add"))

    def test_ls_remote_permission(self):
        rec = Recorder({"git ls-remote": cp(128, err="remote: Permission to x denied")})
        with self.assertRaises(a.PermissionDenied):
            self.push(rec)

    def test_push_permission_denied_cleans_up(self):
        rec = Recorder({"git ls-remote": cp(2), "git push": cp(1, err="remote: Permission to o/r.git denied to u.")})
        with self.assertRaises(a.PermissionDenied):
            self.push(rec)
        self.assertTrue(rec.ran("git worktree remove"))
        self.assertTrue(rec.ran("git branch -D"))


class PermissionWordsTest(unittest.TestCase):
    def test_403_alone_is_not_permission(self):
        with mock.patch.object(a.subprocess, "run", Recorder({"git x": cp(1, err="object 4030abc not found")})):
            with self.assertRaises(RuntimeError):
                a.run(["git", "x"])

    def test_specific_words(self):
        for msg in ("HTTP 403: Forbidden", "error: 403", "must be a collaborator", "Resource not accessible by integration"):
            with mock.patch.object(a.subprocess, "run", Recorder({"gh x": cp(1, err=msg)})):
                with self.assertRaises(a.PermissionDenied, msg=msg):
                    a.run(["gh", "x"])


class BackupTest(unittest.TestCase):
    def test_not_overwritten(self):
        d = tempfile.mkdtemp()
        p1 = a.backup_path(d)
        open(p1, "w").close()
        p2 = a.backup_path(d)
        self.assertNotEqual(p1, p2)
        self.assertTrue(p2.endswith("pr-body.backup.2.md"))


class MarkerTest(unittest.TestCase):
    S, E = prbody.START, prbody.END

    def test_no_marker_start_only_end_only_dup(self):
        prbody.replace_section("本文", "x")
        for bad in (self.S + "\n本文", "本文\n" + self.E, self.S + self.E + self.S + self.E,
                    self.E + "a" + self.S):
            with self.assertRaises(prbody.MarkerError):
                prbody.replace_section(bad, "x")

    def test_normal_and_idempotent(self):
        once = prbody.replace_section("a\n" + self.S + "old" + self.E + "\nb", "新")
        self.assertIn("新", once)
        self.assertNotIn("old", once)
        self.assertEqual(once, prbody.replace_section(once, "新"))


if __name__ == "__main__":
    unittest.main()
