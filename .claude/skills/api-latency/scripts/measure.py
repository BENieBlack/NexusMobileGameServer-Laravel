#!/usr/bin/env python3
"""ローカルの API の応答時間を測る。使い方は SKILL.md を参照。"""
import argparse
import datetime
import json
import os
import sys
import uuid

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from lib import auth as authlib  # noqa: E402
from lib import client as clientlib  # noqa: E402
from lib import envinfo, images, result as resultlib, safety, scenario, stats  # noqa: E402

SKILL_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


def repo_root():
    here = os.path.dirname(os.path.abspath(__file__))
    return os.path.abspath(os.path.join(here, "..", "..", "..", ".."))


def sign_up(client, secret):
    """新規プレイヤーを 1 人作り、Bearer トークンを client に設定する。"""
    body = json.dumps({
        "device_id": "latency-" + uuid.uuid4().hex,
        "device_info": {"os": "iOS", "os_version": "17.0", "model": "latency-check", "app_version": "1.0.0"},
    })
    headers = authlib.request_headers(platform=client.platform)
    headers.update(authlib.sign_up_headers(secret, body, client.platform))
    status, parsed, _ = client.raw("POST", "/api/auth/sign_up", None, body, headers)
    token = None
    if status == 200 and isinstance(parsed, dict):
        token = (parsed.get("token") or {}).get("access_token")
    if not token:
        raise RuntimeError("sign_up に失敗しました（HTTP %s）。CLIENT_SECRET と X-Platform を確認してください" % status)
    client.token = token


def main(argv=None):
    ap = argparse.ArgumentParser(description="ローカル API の応答時間を測る（localhost 限定）")
    ap.add_argument("--scenario", default=os.path.join(SKILL_DIR, "scenarios", "basic.json"), help="シナリオ JSON")
    ap.add_argument("--base-url", default="http://localhost:8090")
    ap.add_argument("--count", type=int, default=50, help="API ごとの測定回数（既定 50）")
    ap.add_argument("--warmup", type=int, default=3, help="統計から外すウォームアップ回数（既定 3）")
    ap.add_argument("--warn-ms", type=float, default=stats.DEFAULT_WARN_MS)
    ap.add_argument("--slow-ms", type=float, default=stats.DEFAULT_SLOW_MS)
    ap.add_argument("--output", default=".latency-results", help="出力先（既定 .latency-results/）")
    ap.add_argument("--no-images", action="store_true")
    a = ap.parse_args(argv)

    if a.count < 1 or a.warmup < 0 or a.warn_ms <= 0 or a.slow_ms < a.warn_ms:
        print("エラー: --count は 1 以上、--warmup は 0 以上、--slow-ms は --warn-ms 以上にしてください", file=sys.stderr)
        return 2
    try:
        safety.check_base_url(a.base_url)
        sc = scenario.load(a.scenario)
    except (safety.UnsafeTarget, scenario.ScenarioError) as e:
        print("エラー: %s" % e, file=sys.stderr)
        return 2

    root = repo_root()
    secret = authlib.find_client_secret(root)
    if not secret:
        print("エラー: CLIENT_SECRET が見つかりません（.env か環境変数）", file=sys.stderr)
        return 2

    client = clientlib.Client(a.base_url)
    print("計測先 %s / シナリオ %s（%d API）/ %d 回 + ウォームアップ %d 回 / 警告線 %g ms・遅い線 %g ms（仮置き）"
          % (a.base_url, sc["name"], len(sc["apis"]), a.count, a.warmup, a.warn_ms, a.slow_ms))
    try:
        sign_up(client, secret)
    except (RuntimeError, OSError) as e:
        print("エラー: %s" % e, file=sys.stderr)
        print("API が起動しているか確認してください（make up）", file=sys.stderr)
        return 1

    entries = []
    aborted = None
    for i, spec in enumerate(sc["apis"], 1):
        try:
            for b in spec["before"]:
                ok, status, _ = client.call(b)
                if not ok:
                    print("  警告: %s の before が失敗（HTTP %s）" % (spec["name"], status), file=sys.stderr)
            warm = [client.call(spec)[0] for _ in range(a.warmup)]
            if warm and not any(warm):
                print("  警告: %s はウォームアップが全て失敗しました（前提不足の可能性）" % spec["name"], file=sys.stderr)
            ms = []
            for _ in range(a.count):
                ok, status, t = client.call(spec)
                ms.append({"ms": t, "ok": ok, "status": status})
        except OSError as e:
            aborted = "%s の計測中に接続が切れた・タイムアウトした（%s）" % (spec["name"], type(e).__name__)
            print("エラー: %s。それまでの結果を残して中断します" % aborted, file=sys.stderr)
            break
        e = resultlib.build_api_entry(i, spec, ms, a.warn_ms, a.slow_ms)
        entries.append(e)
        s = e["stats"]
        fmt = lambda v: "-" if v is None else "%.1f" % v  # noqa: E731
        print("  [%d/%d] %-28s 平均 %s 中央値 %s p95 %s 最大 %s ms エラー %d  %s %s"
              % (i, len(sc["apis"]), spec["name"], fmt(s["mean"]), fmt(s["median"]), fmt(s["p95"]),
                 fmt(s["max"]), s["errors"], e["verdict"], e["flag_text"]))
    client.close()
    if not entries:
        return 1

    now = datetime.datetime.now()
    out_dir = os.path.join(a.output, now.strftime("%Y%m%d-%H%M%S"))
    os.makedirs(out_dir, exist_ok=True)
    info = envinfo.collect(root)
    result = {
        "conditions": dict(info, measured_at=now.strftime("%Y-%m-%d %H:%M:%S"), scenario=sc["name"],
                           count=a.count, warmup=a.warmup, aborted=aborted),
        "thresholds": {"warn_ms": a.warn_ms, "slow_ms": a.slow_ms},
        "apis": entries,
    }
    with open(os.path.join(out_dir, "result.json"), "w", encoding="utf-8") as f:
        json.dump(result, f, ensure_ascii=False, indent=2)
    if not a.no_images:
        images.render_all(result, out_dir)
    print("結果: %s%s" % (out_dir, "（中断した部分結果）" if aborted else ""))
    if any("⚠" in e["flag_text"] for e in entries):
        print("⚠ エラーの多い API があります。結果を確認してください")
    if any("◆" in e["flag_text"] for e in entries):
        print("◆ 跳ねのある API があります。1 回だけ流し直して確かめてください")
    return 1 if aborted else 0


if __name__ == "__main__":
    sys.exit(main())
