"""統計と判定（ネットワーク不要）。"""
import math

DEFAULT_WARN_MS = 200.0  # 仮置き。規約に基準が無い
DEFAULT_SLOW_MS = 500.0  # 仮置き
ERROR_WARN_RATIO = 0.1  # エラー率がこれ以上なら ⚠

VERDICT_OK = "良好"
VERDICT_WARN = "注意"
VERDICT_SLOW = "遅い"
VERDICT_NONE = "計測不可"


def percentile(values, p):
    """最近順位法（nearest-rank）のパーセンタイル。線形補間はしない。

    昇順に並べた n 個の値のうち、rank = ceil(p/100 * n) 番目（1 始まり）を返す。
    p=0 は最小値。値が無いときは None。
    """
    if not values:
        return None
    if p < 0 or p > 100:
        raise ValueError("p は 0〜100")
    s = sorted(values)
    if p == 0:
        return s[0]
    rank = math.ceil(p / 100.0 * len(s))
    return s[max(rank, 1) - 1]


def median(values):
    """中央値。偶数個のときは中央 2 つの平均。"""
    if not values:
        return None
    s = sorted(values)
    n = len(s)
    mid = n // 2
    if n % 2:
        return s[mid]
    return (s[mid - 1] + s[mid]) / 2.0


def summarize(ok_values, error_count):
    """成功した測定値（ミリ秒）だけから統計を作る。エラーは時間に入れず件数だけ数える。"""
    total = len(ok_values) + error_count
    stats = {
        "count_ok": len(ok_values),
        "errors": error_count,
        "error_ratio": (error_count / total) if total else 0.0,
        "mean": None, "median": None, "p95": None, "max": None, "min": None,
    }
    if ok_values:
        stats["mean"] = sum(ok_values) / len(ok_values)
        stats["median"] = median(ok_values)
        stats["p95"] = percentile(ok_values, 95)
        stats["max"] = max(ok_values)
        stats["min"] = min(ok_values)
    return stats


def judge(p95, warn_ms=DEFAULT_WARN_MS, slow_ms=DEFAULT_SLOW_MS):
    """p95 が slow_ms を超えたら「遅い」、warn_ms を超えたら「注意」（ちょうどは超えない）。"""
    if p95 is None:
        return VERDICT_NONE
    if p95 > slow_ms:
        return VERDICT_SLOW
    if p95 > warn_ms:
        return VERDICT_WARN
    return VERDICT_OK


def has_many_errors(stats):
    return stats["errors"] > 0 and stats["error_ratio"] >= ERROR_WARN_RATIO


def is_spiky(stats):
    """最大が p95 の 3 倍を超えたら跳ねありとみなす。"""
    return stats["p95"] is not None and stats["p95"] > 0 and stats["max"] > stats["p95"] * 3
