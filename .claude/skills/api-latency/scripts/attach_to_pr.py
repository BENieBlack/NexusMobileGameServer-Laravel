#!/usr/bin/env python3
"""結果の表と画像を PR 本文に貼る。使い方: attach_to_pr.py <PR 番号> <結果のディレクトリ> [--dry-run]

画像は専用ブランチ screenshots/latency-pr-<PR 番号> の latency/<日時>/ に push する
（一時の git worktree で行い、終わったら消す。main・作業ブランチには触れない）。
"""
import argparse
import json
import os
import shutil
import subprocess
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from lib import prbody  # noqa: E402

PERMISSION_MARKERS = ("must be a collaborator", "permission to", "permission denied", "http 403",
                      "error: 403", "resource not accessible", "authentication failed")
SWITCH_MESSAGE = ("エラー: 有効な gh アカウントに push または PR 編集の権限がありません。\n"
                  "`gh auth switch` で権限のあるアカウントに切り替えてから、もう一度実行してください。")


class PermissionDenied(Exception):
    pass


def run(args, cwd=None, check=True):
    p = subprocess.run(args, cwd=cwd, capture_output=True, text=True)
    if p.returncode != 0 and check:
        err = (p.stderr + p.stdout).lower()
        if any(m in err for m in PERMISSION_MARKERS):
            raise PermissionDenied()
        raise RuntimeError("%s に失敗: %s" % (" ".join(args[:3]), p.stderr.strip()[:300]))
    return p


def backup_path(d):
    """pr-body.backup.md。既にあれば pr-body.backup.<連番>.md にして、元の本文を潰さない。"""
    p = os.path.join(d, "pr-body.backup.md")
    n = 2
    while os.path.exists(p):
        p = os.path.join(d, "pr-body.backup.%d.md" % n)
        n += 1
    return p


def push_images(repo, branch, subdir, result_dir, files, commit_message="docs: 応答時間の画像を追加する"):
    tmp = tempfile.mkdtemp(prefix="latency-wt-")
    wt = os.path.join(tmp, "wt")
    local = "latency-tmp-" + branch.replace("/", "-")
    try:
        ls = run(["git", "ls-remote", "--exit-code", "--heads", "origin", branch], repo, check=False)
        if ls.returncode not in (0, 2):  # 2 だけが「ブランチ無し」。他は認証・ネットワークの失敗
            err = (ls.stderr + ls.stdout).lower()
            if any(m in err for m in PERMISSION_MARKERS):
                raise PermissionDenied()
            raise RuntimeError("git ls-remote に失敗: %s" % ls.stderr.strip()[:300])
        have_remote = ls.returncode == 0
        if have_remote:
            run(["git", "fetch", "origin", branch], repo)
            run(["git", "worktree", "add", "-B", local, wt, "FETCH_HEAD"], repo)
        else:
            run(["git", "worktree", "add", "--detach", wt], repo)
            run(["git", "checkout", "--orphan", local], wt)
            run(["git", "rm", "-rf", "--quiet", "."], wt, check=False)
        dest = os.path.join(wt, subdir)
        os.makedirs(dest, exist_ok=True)
        for f in files:
            shutil.copy2(os.path.join(result_dir, f), dest)
        run(["git", "add", "-A", subdir], wt)
        run(["git", "commit", "--quiet", "-m", commit_message], wt)
        run(["git", "push", "origin", "%s:refs/heads/%s" % (local, branch)], wt)
    finally:
        run(["git", "worktree", "remove", "--force", wt], repo, check=False)
        run(["git", "branch", "-D", local], repo, check=False)
        shutil.rmtree(tmp, ignore_errors=True)


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument("pr", type=int)
    ap.add_argument("result_dir")
    ap.add_argument("--dry-run", action="store_true", help="本文を表示するだけ（push も PR 編集もしない）")
    a = ap.parse_args(argv)
    d = os.path.abspath(a.result_dir)
    try:
        with open(os.path.join(d, "result.json"), encoding="utf-8") as f:
            result = json.load(f)
    except (OSError, ValueError) as e:
        print("エラー: result.json を読めません: %s" % e, file=sys.stderr)
        return 1
    files = sorted(f for f in os.listdir(d) if f.endswith((".png", ".svg")) and (f.startswith("summary.") or f.startswith("api-")))
    if not files:
        print("エラー: 画像がありません（report.py で作り直せます）", file=sys.stderr)
        return 1
    repo = os.path.dirname(os.path.abspath(__file__))
    repo = run(["git", "rev-parse", "--show-toplevel"], repo).stdout.strip()
    stamp = os.path.basename(d)
    branch = "screenshots/latency-pr-%d" % a.pr
    subdir = "latency/%s" % stamp
    try:
        owner_repo = run(["gh", "repo", "view", "--json", "nameWithOwner", "-q", ".nameWithOwner"], repo).stdout.strip()
        old = run(["gh", "pr", "view", str(a.pr), "--json", "body", "-q", ".body"], repo).stdout
        if old.endswith("\n"):
            old = old[:-1]
        section = prbody.build_section(result, owner_repo, branch, subdir, files)
        new = prbody.replace_section(old, section)
        if a.dry_run:
            print(new)
            return 0
        backup = backup_path(d)
        with open(backup, "w", encoding="utf-8") as f:
            f.write(old)
        push_images(repo, branch, subdir, d, files)
        body_file = os.path.join(d, ".pr-body.new.md")
        with open(body_file, "w", encoding="utf-8") as f:
            f.write(new)
        try:
            run(["gh", "pr", "edit", str(a.pr), "--body-file", body_file], repo)
        finally:
            os.remove(body_file)
    except PermissionDenied:
        print(SWITCH_MESSAGE, file=sys.stderr)
        return 3
    except (RuntimeError, prbody.MarkerError) as e:
        print("エラー: %s" % e, file=sys.stderr)
        return 1
    print("PR #%d の本文を更新しました（元の本文: %s）" % (a.pr, backup))
    return 0


if __name__ == "__main__":
    sys.exit(main())
