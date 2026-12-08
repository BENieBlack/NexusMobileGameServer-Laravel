---
name: api-latency
description: ローカルの api（Docker の http://localhost:8090）の API ごとの応答時間を測り、平均・中央値・p95 の表とグラフ画像を PR に貼る。「応答時間を測って」「API の速度」「レイテンシ」「遅くないか」「負荷チェック」「パフォーマンスを測って」「p95」などで発動する。同時に大量のリクエストを送る負荷試験、QA・本番の計測、SQL 1 本の EXPLAIN のときは使わない。
---

# API の応答時間を測る

ホストから 1 本ずつ順に HTTP で呼び、クライアントから見た応答時間（ms）を測る。実装は変えない（計測するだけ）。標準ライブラリだけの Python 3（3.9 可）で動き、pip 不要。計測先は localhost / 127.0.0.1 / ::1 だけ（それ以外は拒否する。解除の手段は無い）。

**どちらを使うか**: どの API が遅いか・統計（平均・p95）はこのスキル。遅い API の中身（SQL の本数・N+1・キャッシュ外れ・処理の流れ）は [api-trace](../api-trace/SKILL.md)。

## 手順

1. 対象 API・回数・警告線を決め、**実行前にユーザーへ見せて確認する**。既定は 1 API あたり 50 回（`--count`）＋ウォームアップ 3 回（統計に入れない）、警告線 200 ms・遅い線 500 ms。
   - 線の既定値は**仮置き**（規約に基準が無い）。ユーザーに基準があればそちらを使う（`--warn-ms` `--slow-ms`）。
2. 環境を確認する。`docker compose ps` で api-php・api-web が Up か見て、`curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8090/up` が 200 になるか確かめる。落ちていれば `make up`。ポートを変えているとき（`docker-compose.override.yml` など）は `--base-url` で渡す。
3. シナリオを選ぶ。既定は `scenarios/basic.json`（auth/login・player/me・friend/list・album/list）。書き込み系は `scenarios/write.json`（前提・外した API は [references/scenario.md](./references/scenario.md) の「書き込みシナリオ」）。他の API は JSON を書く。書き方・状態が変わる API の前提の作り方は [references/scenario.md](./references/scenario.md)。
4. 計測する。

   ```
   python3 .claude/skills/api-latency/scripts/measure.py [--scenario <json>] [--count 50] [--warn-ms 200] [--slow-ms 500] [--base-url http://localhost:8090] [--output .latency-results] [--no-images]
   ```

   - 結果は `.latency-results/<日時>/`（`result.json`、`summary.png`、`api-<連番>-<名前>.png`）。`.latency-results/` は git 管理外。
   - 画像だけ作り直すなら `python3 .claude/skills/api-latency/scripts/report.py <結果のディレクトリ>`。
5. 結果を読む（判断は下表。見方の詳細は [references/result.md](./references/result.md)）。
6. PR に貼る。PR 番号が分かるときだけ実行する。無ければ貼らずに結果のパスを報告する。

   ```
   python3 .claude/skills/api-latency/scripts/attach_to_pr.py <PR 番号> .latency-results/<日時> [--dry-run]
   ```

   - 先に `--dry-run` で本文を確かめる。本文の `<!-- latency:start -->`〜`<!-- latency:end -->` の間だけを置き換える（再実行しても二重にならない）。元の本文は結果ディレクトリの `pr-body.backup.md` に残る。
   - 画像は専用ブランチ `screenshots/latency-pr-<PR 番号>` に一時の worktree から push する。作業ブランチ・main には触れない。PR のマージ後に削除してよい。`screenshots/latency-pr-<N>` は画像専用の孤立ブランチで、作業ブランチ（`feature/` など）の命名規約の例外。
   - 本文のマーカーが片方だけ・重複しているときはエラーで止まる。本文を直してから再実行する。元の本文のバックアップは上書きせず `pr-body.backup.<連番>.md` に残る。
   - 権限エラー（"must be a collaborator" など）が出たら、回避せず、ユーザーに `gh auth switch` を頼んで止まる。
7. 前後を比べるときは、**同じマシン・同じシナリオ・同じ回数**の結果どうしだけにする（結果の「測定条件」で確かめる）。別のマシンの数字は比べない。

## 判断基準

| 結果 | 対応 |
|---|---|
| 判定「良好」 | p95 が警告線以下。そのまま報告する |
| 判定「注意」 | p95 が警告線超。報告し、遅い原因の調査が要るかをユーザーに尋ねる |
| 判定「遅い」 | p95 が遅い線超。報告し、原因調査（クエリ数・N+1 など）を提案する。勝手に実装を直さない |
| ⚠ エラー多（エラーが 1 割以上） | 時間の統計は成功分だけ。まずエラーの原因（HTTP ステータス・error_code）を直す。シナリオの前提不足が多い |
| ◆ 跳ね（最大が p95 の 3 倍超） | マシンが混んでいた可能性。**1 回だけ**流し直し、続くなら本物の跳ねとして報告する |
| 全部エラー（計測不可） | シナリオの body・前提（`before`）を確かめる |

## 注意

- 接続切れ・タイムアウトが起きたら、そこまでの API の結果を `result.json`（`conditions.aborted` に理由）と画像に残して中断し、終了コード 1 で報告する。ウォームアップが全て失敗した API は警告を出す。
- プレイヤーを 1 人新規作成（sign_up）して測る。作ったデータは**開発用 DB に残る**。
- トークン・秘密鍵（`CLIENT_SECRET`）・端末 ID は、ログ・結果・画像・PR 本文に出さない。出ていたら貼らずに直す。
- 冪等キーのヘッダー名はこのサーバーでは `X-Unique-Request-Identifier`（`Idempotency-Key` ではない）。ハーネスが毎回新しい UUID を付ける。
- テスト（統計・判定・SVG・シナリオ・本文置換）: `python3 -m unittest discover -s .claude/skills/api-latency/scripts/tests`
- api-trace（処理の流れのスキル）が `lib/client.py`（`raw_with_headers`）・`lib/svg.py`（`head`・`text`）・`lib/prbody.py`（`replace_section` の `start`/`end`）・`attach_to_pr.push_images`（`commit_message`）を import して使う。これらの引数・公開名は後方互換で、既定の動作は変えない。

## 使わない場面

- 同時に大量のリクエストを送る負荷試験（このスキルは 1 本ずつ順に呼ぶ）。
- QA・本番の計測（localhost 以外は拒否される）。
- SQL 1 本の実行計画（EXPLAIN）の確認。
