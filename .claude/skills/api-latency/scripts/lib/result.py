"""API ごとの結果の組み立て（統計・判定・フラグ）。"""
from . import stats as st


def build_api_entry(index, spec, measurements, warn_ms, slow_ms):
    """measurements: [{"ms": float, "ok": bool, "status": int}]（ウォームアップ除く）。"""
    ok_values = [m["ms"] for m in measurements if m["ok"]]
    errors = sum(1 for m in measurements if not m["ok"])
    s = st.summarize(ok_values, errors)
    flags = []
    if st.has_many_errors(s):
        flags.append("⚠ エラー多")
    if st.is_spiky(s):
        flags.append("◆ 跳ね")
    return {
        "index": index, "name": spec["name"], "method": spec["method"], "path": spec["path"],
        "stats": s, "verdict": st.judge(s["p95"], warn_ms, slow_ms),
        "flag_text": " ".join(flags),
        "error_statuses": sorted({m["status"] for m in measurements if not m["ok"]}),
        "measurements": [{"ms": round(m["ms"], 3), "ok": m["ok"], "status": m["status"]} for m in measurements],
    }
