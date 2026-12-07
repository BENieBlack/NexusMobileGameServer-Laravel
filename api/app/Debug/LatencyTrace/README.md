# LatencyTrace（api-trace のサーバー側の記録）

1 リクエストの処理の流れ（SQL・Redis・マスターのキャッシュ・区間）を記録して Redis に短時間置く、開発用の仕組み。設計の正本は [docs/design/api-trace/design.md](../../../../docs/design/api-trace/design.md)。画像を作るスキル（`.claude/skills/api-trace/`）は別の PR。

## 有効にする条件

- `LatencyTraceServiceProvider`（`bootstrap/providers.php`）の `register()` が、`local` / `testing` のときだけ記録クラス・ルート・ミドルウェアを登録する（`registerFor($app, $environment)`）。production・qa では何も登録しないので、ヘッダーが付いても何も起きず、取得ルートは 404。
- リクエストごとのオプトイン: ヘッダー `X-Latency-Trace: 1`。無いリクエストにはリスナーを付けない（`RecordTraceMiddleware` が値を見るだけ）。
- local では `route:cache` しない（キャッシュすると取得ルートが消えうる）。
- `App\Debug\LatencyTrace` は業務コードから参照しない（`tests/Architecture/LatencyTraceIsolationTest.php`）。

## 取るもの・取らないもの

| 対象 | 取り方 |
| --- | --- |
| SQL | `QueryExecuted`。`bindings` は読まない。`sql` のリテラル（文字列・数値）は保存前に `?` へ置換（`SqlNormalizer`） |
| Redis | `CommandExecuted`。既存・新規の接続すべてに `Connection::setEventDispatcher` を渡す。キー以外の `parameters`（SET の値など）は読まない |
| Cache | `CacheHit` / `CacheMissed` / `KeyWritten`。同じキーの直前の Redis コマンドを 1 行に吸収する（二重に数えない） |
| 区間 | `LARAVEL_START`（未定義なら `REQUEST_TIME_FLOAT`、それも無ければ記録の開始時刻）→ `booted` → `RouteMatched` → `RequestHandled` → `terminating` |
| トランザクション | `TransactionBeginning` / `TransactionCommitted` / `TransactionRolledBack` の印 |
| 取らないもの | バインド値・Redis の値・トークン・ヘッダー値・本文・絶対パス |

### 束ね方（Cache イベントと Redis コマンド）

発火順は「Redis コマンド → Cache イベント」（実機で確認済み）。Cache イベントを受けたとき、キー（`config('cache.prefix')` 付き）が同じ直近の未吸収の Redis コマンドを探して、その行を Cache の行に置き換える（`kind` を `master_cache` / `redis` に、`label` を正規化したキーに、`result` を `hit` / `miss` に。時間は吸収したコマンドの `time`）。`mget` のように 1 コマンドが複数キーを持つときは、2 つ目以降のイベントを `ms: 0` の行にして時間を二重に数えない。対応するコマンドが無い Cache イベント（array ストアなど）は `ms: 0`。`EVAL`（`Cache::add`・ロックの解放など）は Cache イベントが出ないので `EVAL` だけの行になる。

### キーの許可リスト

`KeyNormalizer`。許可リスト外は先頭 1 セグメント＋`…`（先頭が `[a-z][a-z0-9_]*` でないときは `…` だけ）。キーを組み立てる場所を増やしたら、ここと `KeyNormalizerTest` に足す。

| 正規化後 | 元（出どころ） |
| --- | --- |
| `mst:{db}:{table}:all` | `_BaseMstRepository::buildCacheKey` |
| `sys:{table}:{key}`（`schedule`・`current_maintenance` などの固定語は残す。`deploy_key:{deploy_key}`・`id:{id}`。それ以外は `{key}`） | `_BaseSysRepository::buildCacheKey`（`SysDeployRepository`・`SysMaintenanceRepository`） |
| `shard:player:{id}` | `ApiSession` |
| `player_request:{id}` | `LockPlayerRequest` |
| `idempotency:{id}:{uuid}:{path}` | `IdempotencyMiddleware` |
| `billing:idempotency:{id}` | `IdempotencyService`（nexus-core-billing） |
| `billing:google_play:access_token:{hash}` / `billing:app_store:jwt:{hash}` | `GooglePlayApiClient` / `AppStoreApiClient` |
| `signup_rate_limit:device:{device}[:ttl]` / `signup_rate_limit:ip:{ip}[:ttl]` | `ThrottleSignUp` |
| `client_nonce:{nonce}` | `VerifyClientSignature` |
| `throttle_auth:{name}:ip:{ip}` / `throttle_auth:{name}:credential:{hash}`（末尾に `:timer`） | `ThrottleAuth`（`RateLimiter`） |
| `throttle_public_read:{name}:ip:{ip}`（末尾に `:timer`） | `ThrottlePublicRead`（`RateLimiter`） |
| `maintenance:status:cache` | `MaintenanceService::CACHE_KEY` |

## 安全装置

- 記録の失敗（リスナー・`begin()`・保存・ミドルウェア）は握りつぶす。ヘッダー付きのリクエストを 500 にしない。
- `calls`・`tx` は 5000 件（`TraceRecorder::MAX_ENTRIES`）で打ち切り、`truncated: true` にして以降は記録しない。Cache イベントが Redis コマンドを探す範囲は末尾から 200 件。

## 保存と取得

- 保存: `terminating` で Redis（`cache` 接続）に `latency-trace:{uuid}`、TTL 120 秒、1 件 256 KB まで。超えたら `calls` を後ろから落として `truncated: true`。保存の Redis コマンドは記録しない（記録を止めてから書く）。
- 応答ヘッダー: `X-Latency-Trace-Id: <UUID>`（`RequestHandled` で付ける）。
- 取得: `POST /api/debug/latency-trace/get`、body `{"trace_id": "<UUID>"}`。UUID 形式以外は 422、無い・期限切れは 404、あれば保存した JSON をそのまま 200 で返す。読んでも消さない。認証なし。`maintenance` / `platform` / `master.version` のグループの外。

## JSON スキーマ（schema 1。ここで固定）

サンプル: [sample-trace.json](sample-trace.json)。取得 API が返す 1 回分の JSON。クライアント（スキル）は 3 回分を `traces[]` に入れて `trace.json` にする（設計 6 節）。

| キー | 型 | 内容 |
| --- | --- | --- |
| `schema` | int | 常に `1`。キーの追加・意味の変更をするときだけ上げる |
| `total_ms` | number | 起点から `RequestHandled` まで（クライアントから見える応答時間） |
| `total_with_terminate_ms` | number | 起点から `terminating` の最後まで（`terminate` 区間を含む。FPM では応答の送信後） |
| `memory_peak_bytes` | int | `memory_get_peak_usage(true)` |
| `truncated` | bool | 256 KB の上限で `calls` を落としたか |
| `sections[]` | `{kind, start_ms, end_ms}` | `boot` → `routing` → `response` → `terminate` の順で常に 4 つ。境目がつながる（前の `end_ms` = 次の `start_ms`）。ルートが決まらなかったときは `routing` に寄せ、`response` は長さ 0 |
| `calls[]` | 下表 | `start_ms` の昇順（同じなら記録順） |
| `tx[]` | `{event, at_ms}` | `event` は `begin` / `commit` / `rollback` |

`calls[]` の要素（キーは常にすべてある）:

| キー | 型 | 内容 |
| --- | --- | --- |
| `kind` | string | `sql` / `redis` / `master_cache` |
| `start_ms` | number | 起点（`LARAVEL_START` など）からの ms。終了通知の時刻から `ms` を引いて求める（0 未満は 0） |
| `ms` | number | SQL・Redis は通知の `time`。Cache は吸収した Redis コマンドの `time`（吸収できないときは 0） |
| `connection` | string / null | SQL は接続名（`master` / `system` / `shard1`…）、Redis は Redis の接続名（`cache` / `default`）、対応するコマンドが無い Cache 行は null |
| `label` | string | SQL は `?` 置換後の文、Cache は正規化したキー、Cache に吸収されなかった Redis は `GET {正規化したキー}`（キーを持たないコマンドは `EVAL` のようにコマンド名だけ）。200 文字（SQL は 400）で切る |
| `caller` | string / null | `app/…:行`（api 起点）または `packages/…:行`（リポジトリのルート起点）。見つからなければ null |
| `stack` | string[] | `caller` の上の最大 3 フレーム（同じ形式） |
| `result` | string / null | `hit` / `miss` / null（不明。書き込み・SQL・生の Redis） |

数値は ms を小数 2 桁に丸めた値（`0.0` は `0` と書かれることがある）。

## JSON スキーマ（schema 2。spans の追加）

サンプル: [sample-trace-spans.json](sample-trace-spans.json)。schema 1 にキーを足すだけで、既存のキーの名前・意味・単位は変えない。サーバーが schema 2 で保存するのは、`X-Latency-Trace: 1` のリクエストで区間のハンドラ（`Nexus\Core\Tracing\SpanProbe`）が入っているとき（local / testing のヘッダー有りは常に schema 2。`spans` が空でも 2）。ヘッダー無し・本番は schema 1 のまま。正本は [設計 6.1](../../../../docs/design/api-trace/design.md)。スキル側の読み込み（`tracelib/model.py`）は schema 1 と 2 の両方を読み、未知の新しい値は `spans` を無視して警告にする。

| キー | 型 | 内容 |
| --- | --- | --- |
| `schema` | int | `2` |
| `spans_truncated` | bool | 上限（件数・256 KB）で区間を落としたか |
| `spans[]` | `{id, parent, kind, label, start_ms, ms}` | `id` 昇順＝開始順。`id` は欠番を許す。`parent` は親の `id`（null＝最上位。親は必ず先にある） |
| `calls[].span` | int / null | その呼び出しの時点で開いていた最も内側の区間の `id`。無ければ null |

`spans[]` の `kind` は `middleware`（PR 4b まで出ない）/ `controller` / `usecase` / `transaction` / `repository` / `custom`。`label` は FQCN（先頭の `App\` は外す）＋任意で `::メソッド名`、または `(anonymous)` / `{closure}` / `…`。区間にファイル・行・`caller`・値は持たせない。

区間の記録（`SpanProbe`）: `_BaseController::execute()` の `controller`（ラベル `Http\Controllers\…Controller::execute`）、クロージャが `_BaseUseCase` を捕まえているときだけ `usecase`（`…UseCase::handle`）、`UseCaseTrait::executeWithTransaction()` の `transaction`、`_BaseMstRepository`・`_BaseSysRepository` の `queryOrMemory()`（メモリに無くて読むとき）の `repository`。UseCase が取れない書き方は `controller` だけになる。0.05 ms 未満で子も呼び出しも持たない区間は捨てる（`id` は欠番になる）。区間の上限は 2000 件で、超えた分は記録せず `spans_truncated: true`。ヘッダー有りのリクエストの終わりに閉じていない区間（`exit`・致命的エラー）は、その時刻で閉じて trace の `truncated: true` にする。

256 KB を超えるときは、0.05 ms 未満の葉の区間 → 呼び出しを後ろから → 区間を後ろから葉だけ、の順に落とし、`truncated: true`（区間を落としたら `spans_truncated: true` も）にする。葉の区間を落とすとき、その区間を `span` に持つ呼び出しの `span` は親の `id`（親が無ければ null）に付け替える。最後は最上位の区間だけが残り、それでも超えるときは `spans: []` で保存する。

読む側は、`spans` に 1 つでも不正（親が無い・循環・負の時間・`id` の順など）があれば `spans` を全部捨てて警告にする。親子の木が欠けると入れ子と self の計算が誤るため、部分的には残さない。
