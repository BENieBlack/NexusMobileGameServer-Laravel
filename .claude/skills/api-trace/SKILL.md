---
name: api-trace
description: ローカルの api（Docker の http://localhost:8090）の API 1 回の処理の流れ（SQL・Redis・マスターのキャッシュ・区間）を記録し、時系列の画像にして PR に貼る。「処理の流れ」「トレース」「どこが遅い（原因を知りたい）」「N+1」「SQL の本数」「Redis の回数」「キャッシュ外れ」などで発動する。統計は api-latency、処理の流れは api-trace。QA・本番、負荷試験、EXPLAIN、PHP の関数単位のプロファイルのときは使わない。
---

# API の処理の流れを画像にする

対象の API を `X-Latency-Trace: 1` 付きでホストから呼び、サーバーが記録した 1 リクエストの中身（SQL・Redis・マスターのキャッシュ・区間）を取って、1 枚の画像にする。実装は変えない。標準ライブラリだけの Python 3（3.9 可）で動き、pip 不要。計測先は localhost / 127.0.0.1 / ::1 だけ。設計は [docs/design/api-trace/design.md](../../../docs/design/api-trace/design.md)、サーバー側の記録は [api/app/Debug/LatencyTrace/README.md](../../../api/app/Debug/LatencyTrace/README.md)。

## どちらを使うか

| | api-latency | api-trace（このスキル） |
|---|---|---|
| 問い | どの API が遅いか | その API の中で何が遅いか |
| 出力 | 統計表・`summary.png`・`api-<連番>-<名前>.png`（推移） | `trace-<連番>-<名前>.png`（処理の流れ） |
| 回数 | 1 API あたり 50 回＋ウォームアップ | 1 API あたり 1＋3 回 |
| 発動のきっかけ | 応答時間・速度・レイテンシ・p95・負荷チェック | 処理の流れ・トレース・どこが遅い・N+1・SQL の本数・Redis の回数・キャッシュ外れ |

流れ: [api-latency](../api-latency/SKILL.md) で判定が「注意」「遅い」の API を見つける → このスキルで原因を見る。記録のぶん遅くなるので、画像の ms は api-latency の統計と**比べない**。

## 手順

1. 環境を確認する。
   - `docker compose exec -T api-php printenv APP_ENV` が `local`（`testing` も可）であること。それ以外（qa・production）では記録が無効で、動かない。
   - `docker compose ps` で api-php・api-web が Up、`curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8090/up` が 200。落ちていれば `make up`。ポートが違えば `--base-url`。
2. 対象の API を選ぶ。シナリオは api-latency と共有（既定 `../api-latency/scenarios/basic.json`。書き方は [api-latency のシナリオ](../api-latency/references/scenario.md)）。
   - `--only player/me,friend/list`: シナリオの `name` で選ぶ。
   - `--from-result <api-latency の結果ディレクトリ>`: `result.json` の判定が「注意」「遅い」の API だけ（`--include-good` で「良好」も）。画像に警告線・遅い線と判定が重なる。
   - どちらも無ければ止まる（回数が増えるので、全部見るなら `--all` を明示する）。
3. **実行前にユーザーへ見せて確認する**: 対象の API、回数（ウォームアップ 1＋計測 3）、開発用 DB にプレイヤーが 1 人作られること。`--dry-run` で対象と回数だけ表示できる（API は呼ばない）。
4. 計測する。

   ```
   python3 .claude/skills/api-trace/scripts/trace.py --only player/me [--from-result <dir>] [--runs 3] [--warmup 1] [--cold] [--base-url http://localhost:8090] [--output .trace-results] [--no-images] [--dry-run]
   ```

   - 結果は `.trace-results/<日時>/`（`trace-<連番>-<名前>.json`＝記録、同名の `.png`、`meta.json`）。`.trace-results/` は git 管理外。
   - ウォームアップは通常の呼び出しで、マスターのキャッシュを温める。外れる 1 回目を見たいときは `--cold`（ウォームアップ無し・1 回だけ。`--runs` / `--warmup` の指定は上書きされる）。
   - 画像は代表の 1 回（`total_ms` が中央値の回）。上部の数字とカードは計測回の平均。
5. 画像を読む（見方・判断は [references/result.md](./references/result.md)）。
6. PR に貼る。PR 番号が分かるときだけ実行する。無ければ貼らずに結果のパスを報告する。

   ```
   python3 .claude/skills/api-trace/scripts/attach_trace.py <PR 番号> .trace-results/<日時> [--dry-run]
   ```

   - 先に `--dry-run` で本文を確かめる。本文の `<!-- trace:start -->`〜`<!-- trace:end -->` の間だけを置き換える（api-latency の `latency` のマーカーとは別。同じ PR に両方貼れる。再実行しても二重にならない）。元の本文は結果ディレクトリの `pr-body.backup.md` に残る。
   - 画像は専用ブランチ `screenshots/trace-pr-<PR 番号>` に一時の worktree から push する。作業ブランチ・main には触れない。PR のマージ後に削除してよい。
   - マーカーが片方だけ・重複しているときはエラーで止まる。本文を直してから再実行する。
   - 権限エラー（"must be a collaborator" など）が出たら、回避せず、ユーザーに `gh auth switch` を頼んで止まる。

## 判断基準

| 画像で見えること | 対応 |
|---|---|
| 同じ形の SQL が `×N` で多数（N+1 の兆候） | 呼び出し元（ファイル:行 ← 階層）を示し、まとめて取る案（`whereIn`・eager load）を提案する。勝手に直さない |
| マスターのキャッシュが「外れ」 | ウォームアップ後でも外れるなら要調査（キー・TTL・版の切り替え）。`--cold` の 1 回目の外れは正常 |
| 1 本の SQL・Redis が長い | その呼び出し元を示す。EXPLAIN は別途（このスキルでは見ない） |
| SQL・Redis が少ないのに全体が長い | 「処理（PHP＋未計測）」「boot 後のその他」が大きい。「処理（呼び出しの間）」の行・呼び出し元別の合計で、どのクラスの時間かを見る（推定。帰属先は次の呼び出しの呼び出し元）。boot まで・ルート決定の区間も見る |
| 「遅い区間」の表（schema 2 のときだけ） | PHP の自分の時間（php_self ＝ 区間の時間 − 子の区間 − その区間の中の SQL・Redis・マスターの時間）の降順。上から読んで、その区間のコードを見る。self は IO 込み。比率は php_self ÷ PHP 全体（response 区間 − 呼び出しの時間。boot・ルート決定・後処理は含めない） |
| 「要注意」の目印 | php_self が 1 ms 以上かつ PHP 全体の 5% 以上。**目印であって判定ではない**。閾値は実測の根拠が無い仮置きで、実機で見て調整する（0.05 ms 未満を微小にする線も同じ）。付いていなくても、`×N` の多い区間や boot が支配的な API（1 回目・キャッシュ冷え）は別に見る |
| transaction 区間の「BEGIN / COMMIT」（別枠。tx の印があるときだけ） | 最初〜最後の begin の印（BEGIN フェーズ。全接続の `beginTransaction()`・接続の確立を含む）と commit の印（COMMIT フェーズ）の PHP だけの時間。**PHP のロジックではない**ので php_self・順位・要注意からは除いてあり、表に併記する。**別枠は下限**（最初の接続の BEGIN・最初の COMMIT の往復は含まれない可能性がある。印の発火順は未確認）。ガントの濃い帯は別枠を含む（表の php_self は除く）。接続ごとの内訳は印に接続名が無いので出ない。印が無い・順序が崩れている・区間の外のときは別枠なしで従来どおり |
| 「処理（呼び出しの間）」の行（schema 2） | 区間の外の時間だけ（区間の中は測った値があるので推定を出さない） |
| 「応答作成」が大きい | 最後の呼び出しの後（Response の組み立て・JSON 化・ミドルウェアの戻り）。誰かの時間にはしていない |
| 「呼び出しが打ち切られたため…」の警告 | 最後の呼び出しの後は求められない。対象を絞って流し直す |
| 後処理（terminate）が長い | 応答の送信後なのでクライアントには見えない。必要なら別途報告する |
| 記録が上限（truncated） | 後ろの呼び出しが無い。対象を絞って流し直す |
| 「X-Latency-Trace-Id が付きません」 | `APP_ENV` が local / testing でない、または api が最新でない。環境を確かめる |

## 注意

- 記録は local / testing だけ（それ以外の環境ではサーバーが何も登録しない）。計測先は localhost のみで、解除の手段は無い。
- プレイヤーを 1 人新規作成（sign_up）して呼ぶ。作ったデータは**開発用 DB に残る**。
- **個人情報・秘密を出さない**: 記録は SQL のバインド値・Redis の値・トークン・ヘッダー・本文を持たない（サーバー側でそもそも取り込まず、SQL のリテラルは `?`、キーは許可リストで正規化。クライアントも未知のキーと絶対パスを落とし、label の SQL リテラル・UUID・IP・メール様・長い英数字列を再度 `?` / `{id}` / `{ip}` に置き換える。二重防御で、本来の防御はサーバー側）。それでも画像・PR 本文に値・トークン・端末 ID・IP・絶対パスが出ていたら貼らずに直す。`CLIENT_SECRET` は .env か環境変数から読むだけで、出力しない。
- 取得ルート（`POST /api/debug/latency-trace/get`）は認証なし・docker は全インターフェースに公開（8090）。UUID を知らないと引けず、値を持たない設計なので許容している（設計 5 節）。
- 画像の ms はトレース時（記録のぶん遅い）。api-latency の統計と比べない。
- 区間（schema 2）は controller・usecase・transaction・repository が取れる（`usecase` は Controller の書き方によっては出ない）。ミドルウェアの区間は PR 4b 未実装のため出ない（その時間は区間の外か controller の自分の時間に入る）。区間が無い（schema 1・spans が空）ときは、呼び出しの間の時間を次の呼び出しの呼び出し元へ寄せた推定で見る。SQL の行数は出せない。
- 接続切れ・取得失敗が起きたら、そこまでの API の結果を残して中断し、終了コード 1 で報告する。
- テスト（ネットワーク不要）: `python3 -I -m unittest discover -s .claude/skills/api-trace/scripts/tests`
- api-latency から import して使う公開名: `lib/`（client・svg・images・prbody・auth・safety・scenario）、`measure.sign_up`（api-latency の実行スクリプトからの再利用）、`attach_to_pr` の `push_images`・`run`・`backup_path`・`PermissionDenied`・`SWITCH_MESSAGE`。api-latency を動かす・消すと壊れる。同じプロセスで標準ライブラリの `trace` を import しない（api-latency の scripts を `sys.path` に足すため。入口は `trace.py` を直接実行する）。自作は `tracelib/`（`lib` と同名にしない）。入口は標準ライブラリの `trace` と紛れないよう薄くしてある。

## 使わない場面

- 統計（平均・p95）・判定・どの API が遅いか: api-latency。
- QA・本番（localhost 以外は拒否される。サーバー側も local / testing 以外では記録しない）。
- 同時に大量のリクエストを送る負荷試験。SQL 1 本の EXPLAIN。PHP の関数単位のプロファイル（Xdebug 等）。
