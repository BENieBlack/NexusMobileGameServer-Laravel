#!/usr/bin/env python3
"""処理の流れの画像を PR 本文に貼る。使い方: attach_trace.py <PR 番号> <結果のディレクトリ> [--dry-run]

画像は専用ブランチ screenshots/trace-pr-<PR 番号> の trace/<日時>/ に push する（api-latency の push_images を再利用。
一時の git worktree で行い、終わったら消す。main・作業ブランチには触れない）。
本文は <!-- trace:start -->〜<!-- trace:end --> の間だけを置き換える（api-latency の latency マーカーとは別）。
"""
import argparse
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from tracelib import model, paths, render  # noqa: E402

paths.use_latency_lib()
import attach_to_pr as latency_attach  # noqa: E402
from lib import prbody  # noqa: E402

START = "<!-- trace:start -->"
END = "<!-- trace:end -->"
COMMIT_MESSAGE = "docs: 処理の流れの画像を追加する"


def image_files(d):
    return sorted(f for f in os.listdir(d) if f.startswith("trace-") and f.endswith((".png", ".svg")))


def build_section(meta, docs, owner_repo, branch, subdir, files):
    """docs: [(stem, load_trace_json 済み)]。files: 結果ディレクトリ内の画像ファイル名。"""
    by_stem = {f.rsplit(".", 1)[0]: f for f in files}
    lines = ["## 処理の流れ（トレース）", ""]
    lines.append("- 測定日時: %s / シナリオ: %s / 1 API あたり ウォームアップ %d 回 + 計測 %d 回（画像は中央値の回）"
                 % (meta.get("measured_at", "-"), meta.get("scenario", "-"), meta.get("warmup", 0), meta.get("runs", 0)))
    lines.append("- 環境: %s（%s コア）/ %s / ブランチ `%s`（%s）"
                 % (meta.get("cpu_model", "-"), meta.get("cpu_logical_cores", "-"), meta.get("os", "-"),
                    meta.get("git_branch", "-"), meta.get("git_commit", "-")))
    lines.append("- ms は記録（トレース）時の値で、記録のぶん遅くなる。api-latency の統計とは比べない。後処理は応答の送信後で、クライアントから見える時間ではない")
    lines.append("")
    lines.append("| API | 合計（平均 ms） | SQL（本数・ms） | Redis（回数・ms） | マスター（回数・ms・外れ） |")
    lines.append("|---|---:|---:|---:|---:|")
    for _, d in docs:
        m = model.average_metrics(d["traces"])
        lines.append("| %s | %.1f | %.0f 本・%.1f | %.0f 回・%.1f | %.0f 回・%.1f・%.0f |" % (
            d["name"], m["total_ms"], m["sql"]["count"], m["sql"]["ms"], m["redis"]["count"], m["redis"]["ms"],
            m["master"]["count"], m["master"]["ms"], m["master"]["misses"]))
    lines.append("")
    for stem, d in docs:
        f = by_stem.get(stem)
        if f:
            lines.append("**%s**" % d["name"])
            lines.append("")
            lines.append("![%s](%s)" % (d["name"], prbody.image_url(owner_repo, branch, subdir + "/" + f)))
            lines.append("")
    lines.append("画像はブランチ `%s` にあります。この PR のマージ後に削除してかまいません。" % branch)
    return "\n".join(lines)


def load_docs(d):
    docs = []
    for f in sorted(os.listdir(d)):
        if f.startswith("trace-") and f.endswith(".json"):
            docs.append((f[:-5], render.read_trace_json(os.path.join(d, f))))
    return docs


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument("pr", type=int)
    ap.add_argument("result_dir")
    ap.add_argument("--dry-run", action="store_true", help="本文を表示するだけ（push も PR 編集もしない）")
    a = ap.parse_args(argv)
    d = os.path.abspath(a.result_dir)
    try:
        docs = load_docs(d)
        with open(os.path.join(d, "meta.json"), encoding="utf-8") as f:
            meta = json.load(f)
    except (OSError, ValueError, model.TraceFormatError) as e:
        print("エラー: 結果を読めません: %s" % e, file=sys.stderr)
        return 1
    files = image_files(d)
    if not docs or not files:
        print("エラー: trace-*.json か画像がありません", file=sys.stderr)
        return 1
    run = latency_attach.run
    repo = run(["git", "rev-parse", "--show-toplevel"], os.path.dirname(os.path.abspath(__file__))).stdout.strip()
    branch = "screenshots/trace-pr-%d" % a.pr
    subdir = "trace/%s" % os.path.basename(d)
    try:
        owner_repo = run(["gh", "repo", "view", "--json", "nameWithOwner", "-q", ".nameWithOwner"], repo).stdout.strip()
        old = run(["gh", "pr", "view", str(a.pr), "--json", "body", "-q", ".body"], repo).stdout
        if old.endswith("\n"):
            old = old[:-1]
        section = build_section(meta, docs, owner_repo, branch, subdir, files)
        new = prbody.replace_section(old, section, START, END)
        if a.dry_run:
            print(new)
            return 0
        backup = latency_attach.backup_path(d)
        with open(backup, "w", encoding="utf-8") as f:
            f.write(old)
        latency_attach.push_images(repo, branch, subdir, d, files, COMMIT_MESSAGE)
        body_file = os.path.join(d, ".pr-body.new.md")
        with open(body_file, "w", encoding="utf-8") as f:
            f.write(new)
        try:
            run(["gh", "pr", "edit", str(a.pr), "--body-file", body_file], repo)
        finally:
            os.remove(body_file)
    except latency_attach.PermissionDenied:
        print(latency_attach.SWITCH_MESSAGE, file=sys.stderr)
        return 3
    except (RuntimeError, prbody.MarkerError) as e:
        print("エラー: %s" % e, file=sys.stderr)
        return 1
    print("PR #%d の本文を更新しました（元の本文: %s）" % (a.pr, os.path.relpath(backup)))
    return 0


if __name__ == "__main__":
    sys.exit(main())
