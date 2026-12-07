"""trace.py の本体（trace.py は標準ライブラリの trace と紛れないよう薄い入口にしてある）。"""
import argparse
import datetime
import os
import sys

from . import collect, model, paths, render, selection

paths.use_latency_lib()
import measure as latency_measure  # noqa: E402  api-latency の sign_up を再利用する
from lib import auth as authlib  # noqa: E402
from lib import client as clientlib  # noqa: E402
from lib import envinfo, images, safety, scenario  # noqa: E402

DEFAULT_SCENARIO = os.path.join(paths.LATENCY_SCENARIOS, "basic.json")


def build_parser():
    ap = argparse.ArgumentParser(description="ローカル API 1 回の処理の流れ（SQL・Redis・キャッシュ）を画像にする（localhost 限定）")
    ap.add_argument("--scenario", default=DEFAULT_SCENARIO, help="シナリオ JSON（api-latency と共有）")
    ap.add_argument("--only", help="トレースする API 名（シナリオの name をカンマ区切り）")
    ap.add_argument("--from-result", help="api-latency の結果ディレクトリ。判定が「注意」「遅い」の API だけ")
    ap.add_argument("--include-good", action="store_true", help="--from-result で「良好」も含める")
    ap.add_argument("--all", action="store_true", help="シナリオの全 API（回数が増えるので確認の上で）")
    ap.add_argument("--base-url", default="http://localhost:8090")
    ap.add_argument("--runs", type=int, default=3, help="API ごとの計測回数（既定 3）")
    ap.add_argument("--warmup", type=int, default=1, help="ウォームアップ回数（既定 1。マスターのキャッシュを温める）")
    ap.add_argument("--cold", action="store_true", help="ウォームアップ無し・1 回だけ（キャッシュが外れる 1 回目を見る）")
    ap.add_argument("--output", default=".trace-results", help="出力先（既定 .trace-results/）")
    ap.add_argument("--no-images", action="store_true")
    ap.add_argument("--dry-run", action="store_true", help="対象と回数を表示するだけ（API は呼ばない・ユーザーも作らない）")
    return ap


def main(argv=None):
    a = build_parser().parse_args(argv)
    runs, warmup = (1, 0) if a.cold else (a.runs, a.warmup)
    if runs < 1 or warmup < 0:
        print("エラー: --runs は 1 以上、--warmup は 0 以上にしてください", file=sys.stderr)
        return 2
    try:
        safety.check_base_url(a.base_url)
        sc = scenario.load(a.scenario)
        result = selection.load_result(a.from_result) if a.from_result else None
        picked = selection.select_apis(sc["apis"], [n.strip() for n in a.only.split(",") if n.strip()] if a.only else None,
                                       result, a.include_good, a.all)
    except (safety.UnsafeTarget, scenario.ScenarioError, selection.SelectionError) as e:
        print("エラー: %s" % e, file=sys.stderr)
        return 2
    info = selection.latency_info(result) if result else {}

    print("トレース先 %s / シナリオ %s / 対象 %d API（%s）/ 1 API あたりウォームアップ %d 回 + 計測 %d 回"
          % (a.base_url, sc["name"], len(picked), ", ".join(p["name"] for p in picked), warmup, runs))
    print("開発用 DB にプレイヤーが 1 人作られます（sign_up）。")
    if a.dry_run:
        return 0

    root = paths.repo_root()
    secret = authlib.find_client_secret(root)
    if not secret:
        print("エラー: CLIENT_SECRET が見つかりません（.env か環境変数）", file=sys.stderr)
        return 2
    client = clientlib.Client(a.base_url)
    try:
        latency_measure.sign_up(client, secret)
    except (RuntimeError, OSError) as e:
        print("エラー: %s" % e, file=sys.stderr)
        print("API が起動しているか確認してください（make up）", file=sys.stderr)
        return 1

    now = datetime.datetime.now()
    out_dir = os.path.join(a.output, now.strftime("%Y%m%d-%H%M%S"))
    os.makedirs(out_dir, exist_ok=True)
    chrome = None if a.no_images else images.find_chrome()
    if not a.no_images and not chrome:
        print("警告: Chrome が見つからないので SVG のまま残します。CHROME_BIN で指定できます。", file=sys.stderr)
    log = lambda m: print(m, file=sys.stderr)  # noqa: E731
    made, aborted = [], None
    for i, spec in enumerate(picked, 1):
        try:
            traces = collect.measure_api(client, spec, runs, warmup, log=log)
        except collect.TraceUnavailable as e:
            aborted = "%s: %s" % (spec["name"], e)
            print("エラー: %s。それまでの結果を残して中断します" % aborted, file=sys.stderr)
            break
        except OSError as e:
            aborted = "%s の計測中に接続が切れた・タイムアウトした（%s）" % (spec["name"], type(e).__name__)
            print("エラー: %s。それまでの結果を残して中断します" % aborted, file=sys.stderr)
            break
        if not traces:
            print("  警告: %s は成功した呼び出しが無く、トレースできませんでした" % spec["name"], file=sys.stderr)
            continue
        doc = model.build_trace_json(spec, traces)
        stem = render.file_stem(i, spec["name"])
        render.write_json(os.path.join(out_dir, stem + ".json"), doc)
        image = None
        if not a.no_images:
            image = render.render_one(doc, out_dir, stem, info.get(spec["name"]), chrome)
        m = model.average_metrics(doc["traces"])
        print("  [%d/%d] %-24s 合計 %.1f ms（代表 %d 回目）SQL %.0f 本 Redis %.0f 回 マスター %.0f 回  %s"
              % (i, len(picked), spec["name"], m["total_ms"], doc["representative"] + 1, m["sql"]["count"],
                 m["redis"]["count"], m["master"]["count"], image or ""))
        made.append(stem)
    client.close()
    if not made:
        return 1
    meta = dict(envinfo.collect(root), measured_at=now.strftime("%Y-%m-%d %H:%M:%S"), scenario=sc["name"],
                runs=runs, warmup=warmup, from_result=bool(result), aborted=aborted)
    render.write_json(os.path.join(out_dir, "meta.json"), meta)
    print("結果: %s%s" % (out_dir, "（中断した部分結果）" if aborted else ""))
    return 1 if aborted else 0
