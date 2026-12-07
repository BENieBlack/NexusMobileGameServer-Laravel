"""トレースする API の選択（設計 8 節・Q9）。シナリオの書式は api-latency と共有し、変えない。"""
import json
import os


class SelectionError(Exception):
    pass


def load_result(result_dir):
    """api-latency の結果ディレクトリの result.json を読む。"""
    p = os.path.join(result_dir, "result.json")
    try:
        with open(p, encoding="utf-8") as f:
            data = json.load(f)
    except (OSError, ValueError) as e:
        raise SelectionError("result.json を読めません: %s" % e)
    if not isinstance(data, dict) or not isinstance(data.get("apis"), list):
        raise SelectionError("result.json の形が違います（apis がありません）")
    return data


def latency_info(result):
    """名前 → {"verdict", "warn_ms", "slow_ms", "mean"}（画像の判定・警告線用）。"""
    t = result.get("thresholds") or {}
    out = {}
    for a in result["apis"]:
        if isinstance(a, dict) and isinstance(a.get("name"), str):
            out[a["name"]] = {"verdict": a.get("verdict"), "warn_ms": t.get("warn_ms"), "slow_ms": t.get("slow_ms"),
                              "mean": (a.get("stats") or {}).get("mean")}
    return out


def select_apis(scenario_apis, only=None, result=None, include_good=False, all_apis=False):
    """シナリオの API から対象を選ぶ。シナリオの順を保つ。何も指定が無ければ SelectionError（全件は --all で明示）。"""
    names = [a["name"] for a in scenario_apis]
    if not (only or result is not None or all_apis):
        raise SelectionError("対象が指定されていません。--only <名前,…>・--from-result <ディレクトリ>・--all のどれかで指定してください"
                             "（シナリオの API: %s）" % ", ".join(names))
    chosen = set(names)
    if result is not None:
        want = {"注意", "遅い"} if not include_good else None
        chosen &= {a["name"] for a in result["apis"]
                   if isinstance(a, dict) and (want is None or a.get("verdict") in want)}
    if only:
        unknown = [n for n in only if n not in names]
        if unknown:
            raise SelectionError("シナリオに無い API 名です: %s（あるのは %s）" % (", ".join(unknown), ", ".join(names)))
        chosen &= set(only)
    picked = [a for a in scenario_apis if a["name"] in chosen]
    if not picked:
        raise SelectionError("対象の API がありません（result.json に「注意」「遅い」の API が無いか、シナリオと名前が合いません。"
                             "全部見るなら --include-good）")
    return picked
