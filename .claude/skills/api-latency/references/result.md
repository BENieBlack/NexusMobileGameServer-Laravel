# 結果の見方

## result.json

- `conditions`: 回数（`count`）、ウォームアップ（`warmup`）、日時、シナリオ名、git ブランチ名とコミット先頭 7 文字、CPU の機種名と論理コア数、OS 名。ホスト名・ユーザー名・絶対パスは入れない。
- `thresholds`: `warn_ms` `slow_ms`。
- `apis[]`: `stats`（`mean` `median` `p95` `max` `min` `errors` `error_ratio`）、`verdict`、`flag_text`（⚠ / ◆）、`error_statuses`、`measurements`（1 回ごとの `ms` `ok` `status`。全測定値）。

## 計測と統計の決まり

- 時間は `time.perf_counter()` で、リクエスト送信から本文を読み終えるまで（クライアントから見た時間）。接続は使い回す。
- 成功は「HTTP 200 かつ本文に `error_code` が無い」。それ以外（299 の業務エラー・409・500 など）は**エラー**で、時間の統計に入れず件数だけ数える。
- p95 は**最近順位法**（nearest-rank）。昇順に並べた n 個の `ceil(0.95 × n)` 番目。線形補間はしない（50 回なら 48 番目）。回数が少ないと p95 は最大値に近づく。
- 判定は p95 で行う。警告線ちょうどは超えない扱い（200 ms ちょうどは「良好」）。
- ⚠ はエラー率 1 割以上、◆ は最大が p95 の 3 倍超。

## 画像

- `summary.png`: 全 API の平均・中央値・p95 の横棒＋警告線（橙）・遅い線（赤）。
- `api-<連番>-<slug>.png`: 1 回ごとの時間の推移。点が 1 回の測定、破線が中央値・p95、赤い × がエラー。
- Chrome は `CHROME_BIN` → macOS の Google Chrome → PATH の google-chrome / chromium の順に探す。見つからなければ SVG のまま残す（GitHub の PR には SVG でも貼れる）。
