# api-trace 設計（1 リクエストの処理の流れを画像にする新スキル）

開発ツールの設計なので 1 ファイル（他の `docs/design/*/` の api.md・db.md・sequence.md の構成は取らない）。

`.claude/skills/api-trace/`（新規）の設計。1 つの API 呼び出しの中で起きたこと（SQL・Redis・マスターのキャッシュ・区間）を記録し、1 枚の画像にして PR に貼る。**設計のみ**（コードは次の PR）。サーバー側の記録（PR 1）は実装済みで、実機で確かめた結果を 13 節に反映した。

- 既存スキル: `.claude/skills/api-latency/`（API ごとの応答時間の統計と画像。**変えない**）
- 凡例: 「確認」= このリポジトリのコード・`api/composer.lock`・`api/vendor`（Laravel v13.45.0）を読んで確かめた。「仮置き」= AI の既定案（人が決める。12 節に一覧）。「要確認」= 読んでも確かめられず、実装時に実行で確かめる。

## 1. 目的と対象外

| | 内容 |
| --- | --- |
| 目的 | 「遅い」の原因（SQL の本数・N+1・マスターのキャッシュ外れ・Redis の回数）を、リクエスト 1 回の時系列で見せる。PR に画像で貼れる |
| 対象外 | 統計（平均・p95）・判定（api-latency の担当）。本番・QA の計測（local / testing 限定）。EXPLAIN。負荷試験。PHP の関数単位のプロファイル（Xdebug 等は入れない）。SQL の行数（4.1 の理由で出せない） |

## 2. 2 スキルの責務と使い分け

| | api-latency（既存） | api-trace（新規） |
| --- | --- | --- |
| 問い | どの API が遅いか | その API の中で何が遅いか |
| 出力 | 統計表・`summary.png`・`api-<連番>-<名前>.png`（推移） | `trace-<連番>-<名前>.png`（処理の流れ） |
| 回数 | 50 回＋ウォームアップ | 1 API あたり 1＋3 回（9 節） |
| サーバー | 変更なし | トレース記録（local / testing のみ。3・4 節） |
| 発動のきっかけ | 応答時間・速度・レイテンシ・p95・負荷チェック | 処理の流れ・トレース・どこが遅い・N+1・SQL の本数・Redis の回数・キャッシュ外れ |

**流れ**: api-latency で遅い API（判定「注意」「遅い」）を見つける → api-trace で原因を見る。両方の SKILL.md に上の表（「どちらを使うか」）と相互リンクを書く。description は互いの発動語を含めず、末尾に「統計は api-latency、処理の流れは api-trace」と書く（発動が重なる語は「遅い」だけなので、api-trace 側は「どこが遅い」「原因」と組で書く）。

## 3. 全体構成

```mermaid
flowchart LR
  subgraph skill[".claude/skills/api-trace"]
    M[trace.py] --> R[tracelib/svg_trace.py]
    R --> PNG[trace-NN-name.png]
    A[attach_to_pr.py]
  end
  M -- "X-Latency-Trace: 1" --> API
  subgraph API["api (local/testing のみ)"]
    REC[TraceRecorder\nDB::listen / Redis events / Cache events\nlifecycle marks]
    REC -- "terminating で保存" --> RDS[(Redis\nlatency-trace:{id}\nTTL 120s)]
    RT["POST /api/debug/latency-trace/get"] --> RDS
  end
  API -- "X-Latency-Trace-Id" --> M
  M -- "POST ... {id}" --> RT
  PNG --> A --> PR[PR 本文]
```

## 4. 記録の方式（サーバー）

### 4.1 何をどこで取るか

Laravel は v13.45.0（確認: `api/composer.lock`）。Redis クライアントは phpredis（確認: `api/config/database.php` の既定）。

| 対象 | 取り方 | コスト・制約 |
| --- | --- | --- |
| SQL | `DB::listen`（`QueryExecuted`: `sql` `bindings` `time`〔ms〕`connectionName`。確認）。**`bindings` は読まない・保存しない**。`sql` は `?` のまま。呼び出し元は `debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40)` から `vendor/`・`Illuminate`・記録クラス自身を除いた先頭の `app/`・`packages/` のフレーム（ファイル:行）と、その上の数フレーム（呼び出し階層）を取る | 1 本あたり backtrace 1 回。トレースが有効なリクエストだけで有効（4.3）。**行数は取れない**（`QueryExecuted` に行数が無い。確認）。出さない |
| Redis のコマンド | `CommandExecuted`（`command` `parameters` `time`。確認）。**第一案: 既存・新規の接続に `Redis::connection($name)->setEventDispatcher($events)` を直接呼ぶ**（`Connection::setEventDispatcher` は public。確認: `Redis/Connections/Connection.php` L320）。`Redis::enableEvents()` は Laravel 本体から一度も呼ばれず（確認）、接続は作られた時点でしか dispatcher を受け取らない（確認: `RedisManager` L153）ので、PHPUnit の `TestCase::setUp` のように接続が先に作られていると効かない。対象の接続名（cache・default・lock 用）は設定から全部回す。`enableEvents()` の併用は新規接続用 | `parameters` の値（SET の値）は**捨て、キーだけ**使う。`parameters` の型は混在（`mixed`）なので PHPStan level 8 ではイベントのプロパティを `is_string`/`is_array` で絞る（実装 PR の注意） |
| キャッシュ | `CacheHit` / `CacheMissed` / `KeyWritten`（`key` を持つ。**時間は持たない**。確認: `Cache/Repository.php`）。`remember()` の外れ→書き込みは MISS→DB（SQL）→`KeyWritten` の順に見える | 「外れ」の根拠はこのイベントだけ（Q5）。**二重計上の規則と時間の出どころは下の「束ね方」** |

**束ね方（規則。実装 PR の最初のテストで固定する）**:

- 1 回の `Cache` 呼び出しは「Cache イベント 1 件」と「Redis コマンド 1 件以上」の 2 通りに見える。**画像の 1 行は Cache イベントを基準**にし、同じキーの直前の Redis コマンド（`GET`/`SET`/`SETEX`/`EXISTS` など）を**時間の出どころ**として吸収する（Redis 側を別の行にしない）。
- 突き合わせ: Cache イベントの `key` は prefix **なし**、Redis コマンドの `parameters[0]` は prefix **付き**（確認: `RedisStore` L85）。コマンド側から `config('cache.prefix')` を外して比べる。
- `CacheHit` / `CacheMissed` の時間 = 直前の同キーの `GET` の `CommandExecuted.time`。`KeyWritten` の時間 = 同キーの `SET`/`SETEX` の時間。`remember()` の外れでは、MISS 行（`GET` の時間）→ SQL 行 → 書き込み行（`SETEX` の時間）の 3 行になり、画像では MISS 行に「外れ」を付ける。
- 対応するコマンドが無いとき（`Cache::lock` の `EVAL` など Cache イベントが出ないもの）は、Redis コマンドを単独の「Redis」行にする。キーの無いコマンド（`EVAL` 等）は `command` 名だけをラベルにする。
- `start_ms` は**終了時の通知**から逆算する: `start_ms = イベントを受けた時刻（LARAVEL_START 起点）− time`。`QueryExecuted.time`・`CommandExecuted.time` はいずれも ms（確認）。Cache イベントの `start_ms` は吸収した Redis コマンドの `start_ms`。
- 6 節の例の `master_cache` の `ms: 0.6` は、吸収した `GET` の `CommandExecuted.time`（0.6 ms）。
| 区間 | 下表 | `LARAVEL_START` は `public/index.php` が `define` するので、PHPUnit・artisan では**未定義**。未定義のときは `$_SERVER['REQUEST_TIME_FLOAT']`、それも無ければ記録の開始時刻にフォールバックする |
| トランザクション | `TransactionBeginning` / `TransactionCommitted` / `TransactionRolledBack`（確認）を印として出す。ガントに縦線で重ねる | 行ロックの待ちは取れない。`FOR UPDATE` を含む文は SQL の文で分かるので、表に出るだけ（待ち時間の切り出しはしない。仮置き。Q6） |
| ミドルウェア・UseCase 単位 | **取らない**（仮置き。Q6） | ミドルウェアの入り口・出口にフックが無く（グローバルに足すと全ミドルウェアを触る）、UseCase は `_BaseController::execute()` に記録の呼び出しを足すことになる。まず SQL・Redis の位置から見分けられるかを使ってみて決める。入れるなら次の PR で |
| メモリ | `memory_get_peak_usage(true)` を `terminating` で記録 | |

**区間の境目**（イメージの 4 色。フックはすべて Laravel の既存イベント・コールバック。確認: `Routing/Events/*`・`Foundation/Http/Events/RequestHandled`・`Application::booted/terminating`）:

| 区間 | 始まり | 終わり |
| --- | --- | --- |
| boot まで | `LARAVEL_START`（`api/public/index.php` L6 で `define`。確認） | `$app->booted()` のコールバック |
| ルートの決定 | boot の終わり | `RouteMatched` |
| レスポンスの作成 | `RouteMatched` | `RequestHandled` |
| 後処理 | `RequestHandled` | `terminating` の最後（保存の直前） |

**注意**: FPM では `terminating` はレスポンス送信後に走るため、「後処理」は**クライアントから見える応答時間ではない**（画像に注記する。`total_ms` は `RequestHandled` までと、後処理を含む値を両方持つ）。`X-Latency-Trace-Id` ヘッダーは `RequestHandled` で付ける（`terminating` では間に合わない）。

ミドルウェアの時間は「レスポンスの作成」に含まれる。`ResolveMasterVersion`（`sys_deploy` を読み mst 接続を切り替える。確認）・`CheckMasterHash`・`LockPlayerRequest`（`Cache::lock`。確認）・`IdempotencyMiddleware` の Redis・SQL は、呼び出し元のファイル名で見分けられる。

### 4.2 Nexus のキャッシュの実際（確認）

APCu は使っていない。

| 種類 | 仕組み | 画像での扱い |
| --- | --- | --- |
| マスター | `_BaseMstRepository::queryOrMemory()` が `Cache::store('redis')->remember('mst:{版のDB名}:{テーブル}:all', 3600, ...)`。外れたら `master` 接続で全件 SELECT。取得後はリポジトリ内のメモリに持つ（2 回目以降は Redis にも行かない）。版の DB 名は `CurrentMasterVersion`（`sys_deploy` の `start_at` 基準）が決める | 「キャッシュ（マスター）」= キーが `mst:` で始まる Cache の呼び出し。当たり／外れは `CacheHit`/`CacheMissed` |
| sys 系 | `_BaseSysRepository` のキー `sys:{テーブル}:{キー}`、Redis（`shard:player:…` は `ApiSession` が接続名を 3600 秒置くキー。確認） | 「Redis」。外れは同様に Cache イベントがあれば出す |
| ロック・冪等・署名・レート制限 | `Cache::lock("player_request:{id}")`、`IdempotencyMiddleware` の `Cache::has/add`、`VerifyClientSignature` の nonce、`ThrottleSignUp` の IP・端末のキー、`ThrottleAuth`/`ThrottlePublicRead` の `RateLimiter` | 「Redis」 |
| マスターの版 | `SysDeployRepository::selectSchedule()` は `Cache::store('redis')->remember('sys:sys_deploy:schedule', …)`（確認。`sys_deploy` の他のキーも同様）。**ウォーム時は Redis（`sys:sys_deploy:schedule` の当たり）**で SQL は出ない。外れた最初の 1 回だけ SQL（`sys_deploy` ほか）が出る | 「Redis」。`ResolveMasterVersion` 由来と呼び出し元で分かる |

分類は**キーの先頭**で決める（`mst:` → マスター、それ以外の Redis → Redis）。内訳カードの項目は「PHP の中の時間」「SQL（本数・合計時間）」「Redis（回数・時間・外れ）」「キャッシュ・マスター（回数・時間・外れ）」「boot 後の SQL・Redis 以外の時間」。

### 4.3 有効にする条件と安全

| 項目 | 内容 |
| --- | --- |
| 環境 | 専用の `LatencyTraceServiceProvider`（`register()` から環境条件付きで登録。`AppServiceProvider` には書かない）が、`app()->environment(['local', 'testing'])` のときだけ記録クラス・ルートを**登録する**（`RecordingScenarioSeeder::assertSafeEnvironment` と同じ思想。確認）。それ以外は登録しないので、ヘッダーが付いても何も起きない。登録処理は 1 つのクラスメソッド（環境を引数で受ける）に切り出し、テストで `production` を渡して確かめる。**運用上の注意**: `route:cache` 済みの local ではルートが消えうるので、local でルートをキャッシュしない |
| リクエストごとのオプトイン | ヘッダー `X-Latency-Trace: 1`（仮置き。Q2）があるリクエストだけ記録する。無ければリスナーを付けない（通常の計測のオーバーヘッドは 0 のはず。測って確かめる: 10 節） |
| 置き場 | `api/app/Debug/LatencyTrace/`（仮置き。Q3）。理由: `packages/` は `App\` を参照できず（CLAUDE.md）、記録は api 固有（ルート・ミドルウェア）。`app/Debug` は既存のアーキテクチャテストの走査対象外（`app/Domain/*`・`app/Repositories/*`・`app/Models/*` を glob。確認）だが、`Psr4ConsistencyTest` は `app/` 全体を見る。PHPStan level 8 は通す。`LatencyTraceServiceProvider` は `bootstrap/providers.php` に常時載せ、`register()` の中で環境を見て local / testing のときだけ登録する（実装済み） |
| 記録しないもの | SQL のバインド値・Redis の値（SET の引数）・トークン・`CLIENT_SECRET`・端末 ID・リクエスト／レスポンスの本文・ヘッダー値・個人情報。**そもそも取り込まない**（マスクではなく、`bindings`・`parameters` の値を読まない設計）。SQL は `?` のまま |
| SQL の直書き | 値の直書きは**実在する**（例: `DB::raw('current_progress + '.$delta)`）。バインド値を読まないだけでは足りないので、保存前に**文字列リテラル（`'…'`・`"…"`）と数値リテラルを必ず `?` に置換**する（識別子の `` `col1` `` と、`limit`・`in (?, ?)` の並びは残す） |
| キーの形（許可リスト方式） | 正規表現で「ID っぽいもの」を探すのでなく、**既知プレフィックスの許可リスト**で決める。許可リスト: `mst:`（`mst:{db}:{table}:all`）、`sys:`（`sys:{table}:{key}`）、`shard:player:`（`shard:player:{id}`）、`player_request:`（`{id}`）、`idempotency:`（`idempotency:{id}:{uuid}:{path}` → `idempotency:{id}:{uuid}:{path}`）、`signup_rate_limit:`（`signup_rate_limit:device:{device}` / `signup_rate_limit:ip:{ip}` → 値を `{device}` / `{ip}` に）、`client_nonce:`（`client_nonce:{nonce}`）。実装 PR の最初に `Cache::`・`RateLimiter::`・`Redis::` のキー組み立てを grep して網羅する（`ThrottleAuth`/`ThrottlePublicRead` のキー、`MaintenanceService::CACHE_KEY`、`AppStoreApiClient`/`GooglePlayApiClient` のトークンのキーなどを確認）。プレフィックス以降は**プレフィックスごとに形を決めて置換**（上記）。**許可リスト外のキーは先頭 1 セグメント＋`…`だけ**（例 `unknown_key:…`）。例: `mst:nexus-local-master-2026010101-ab12…:mst_item:all` → `mst:{db}:mst_item:all` |
| 呼び出し元 | ファイルの相対パスと行だけ。`base_path()` で相対化し、`packages/` は `realpath` で repo ルート相対にする（`packages/nexus-*/src/…`）。絶対パスは保存しない |
| 接続名のラベル | SQL の表の「接続」列に `QueryExecuted.connectionName` をそのまま出す（`master` / `system` / `shard1`…。TiDB モードでは `shard1`）。値ではなく設定上の名前なので機密ではない |
| 保証の取り方 | (1) 登録メソッドに `production` を渡して何も登録されないことのテスト（10 節）、(2) `AgentDocsInSyncTest` 流に、`app/Debug` の外から `Debug\LatencyTrace` を参照しないことのアーキテクチャテスト、(3) ルートが local/testing 以外で 404 |

## 5. 取り出し方

**推奨: 応答にはトレース ID だけ付け、本体は Redis に短時間置いて別リクエストで取る**（仮置き。Q4）。

| 項目 | 内容 |
| --- | --- |
| 応答ヘッダー | `X-Latency-Trace-Id: <UUID>`（トレース時だけ。本文は変えない） |
| 保存 | `terminating` で Redis に保存。キー `latency-trace:{id}`、TTL 120 秒、1 トレースの上限 256 KB（超えたら呼び出しを後ろから落として `truncated: true`）。**この保存自体の Redis コマンドは記録しない**（記録を止めてから書く） |
| 取得 | `POST /api/debug/latency-trace/get`（body `{"trace_id": ...}`）。local/testing のときだけ登録。認証なし（Q3）。`PostOnlyRoutesTest` は POST なのでそのまま通る |
| ルートの置き場 | `routes/api.php` の L53 以降の `maintenance` / `platform` / `master.version` のグループ（確認）の**外**に置く（中だとメンテ中は 503、`X-Platform` 無しは 400 になり、master.version が `sys_deploy` を要求する） |
| 入力の検証 | `trace_id` は UUID 形式だけ受け付け、キーは `latency-trace:{id}` 固定（任意のキーを読ませない） |
| 公開範囲のリスク | docker の `api-web` は 8090:80 で**全インターフェースに公開**されている（確認: `docker-compose.yml`）。同じネットワークの他の端末から取得ルートが叩ける。トレースは値を持たない設計（4.3）で、UUID を知らないと引けないので許容する（Q3）。気になるなら公開を `127.0.0.1:8090:80` に絞る（別案） |
| 削除 | 読み取り後に消さず TTL（120 秒）のまま（クライアントの再試行と衝突するため） |
| 理由 | `Server-Timing` 等の応答ヘッダーに全部載せると、nginx の既定のバッファ（設定なし。確認: `docker/api-nginx/api-nginx.conf` に `fastcgi_buffer_size` 無し）を超えて 502 になりうる。数十回の呼び出しでは数 KB を超える |
| 別案 | gzip＋base64 を `X-Latency-Trace` 応答ヘッダーに入れる（1 往復で済むが 3 KB 程度で打ち切る必要がある）。Redis の保存を使わず Docker 経由で読む（クライアントが docker に依存する） |
| クライアント | trace.py が、対象 API を呼ぶ → 応答ヘッダーの ID → 取得 API で JSON を取る。`PHP の保存は terminating` なので、取得が早すぎて無いときは 100 ms 間隔で最大 5 回再試行 |

## 6. 中間データ（JSON）スキーマ

`trace.json`（サーバーの保存形式＝クライアントが結果ディレクトリに書く形式。値は出さない）。`result.json` とは別ファイル。実装では API ごとに `trace-<連番>-<slug>.json` に 1 つずつ書き、測定条件は `meta.json` に別に書く（複数 API を 1 ファイルにはしない）。

```json
{
  "schema": 1,
  "name": "player/me", "method": "POST", "path": "/api/player/me",
  "runs": 3, "representative": 1,
  "traces": [{
    "total_ms": 131.0, "total_with_terminate_ms": 142.3, "memory_peak_bytes": 31457280, "truncated": false,
    "sections": [
      {"kind": "boot", "start_ms": 0.0, "end_ms": 21.4},
      {"kind": "routing", "start_ms": 21.4, "end_ms": 24.0},
      {"kind": "response", "start_ms": 24.0, "end_ms": 131.0},
      {"kind": "terminate", "start_ms": 131.0, "end_ms": 142.3}
    ],
    "calls": [
      {"kind": "redis", "start_ms": 30.2, "ms": 0.4, "connection": "cache",
       "label": "sys:sys_deploy:schedule",
       "caller": "app/Repositories/System/SysDeployRepository.php:72",
       "stack": ["app/Persistence/CurrentMasterVersion.php:47"], "result": "hit"},
      {"kind": "sql", "start_ms": 50.0, "ms": 1.8, "connection": "shard1",
       "label": "update `trx_x` set `n` = n + ? where `id` = ?",
       "caller": "app/Repositories/…:88", "stack": [], "result": null},
      {"kind": "master_cache", "start_ms": 41.0, "ms": 0.6,
       "label": "mst:{db}:mst_item:all", "caller": "packages/nexus-core/src/Repositories/Master/_BaseMstRepository.php:62", "stack": [], "result": "hit"},
      {"kind": "redis", "start_ms": 12.0, "ms": 0.3, "label": "GET player_request:{id}", "caller": "…", "stack": [], "result": null}
    ],
    "tx": [{"event": "begin", "at_ms": 80.0}, {"event": "commit", "at_ms": 95.2}]
  }]
}
```

- `total_ms` は起点から `RequestHandled` まで（クライアントから見える応答時間）、`total_with_terminate_ms` は `terminating` の最後まで（後処理込み。4.1 の注意）。サーバーが保存・返すのは `traces[]` の 1 要素（`schema` を足した形）で、`name` / `method` / `path` / `runs` / `representative` / `traces[]` はクライアントが組む。実装済みのスキーマの正本は `api/app/Debug/LatencyTrace/README.md`、サンプルは `api/app/Debug/LatencyTrace/sample-trace.json`（テストでキーの一致を固定。PR 3 の画像生成のテストはこのサンプルを使える）。
- `kind` は `sql` / `redis` / `master_cache`。`result` は `hit` / `miss` / null（不明）。`start_ms` は `LARAVEL_START`（無ければ代替。4.1）起点で、終了通知の時刻から `time` を引いて求める。`ms` は SQL・Redis は通知の `time`、Cache は吸収した Redis コマンドの `time`（4.1「束ね方」）。`sys:sys_deploy:schedule` の行はウォーム時の姿（外れた最初の 1 回だけ後ろに SQL が付く）。`traces[]` は 1 回ごと。
- 保存するのはここにあるものだけ。バインド値・Redis の値・ヘッダー・本文のフィールドは**スキーマに無い**。クライアントも JSON を書く前に未知のキーを落とす。

## 7. 出力（画像）

標準ライブラリだけで動く制約は**保てる**（確認: api-latency の画像は、標準ライブラリで SVG 文字列を作り（`lib/svg.py`）、ヘッドレス Chrome で PNG にする（`lib/images.py`）。Chrome が無ければ SVG のまま残す）。追加の依存は入れない。日本語フォントは Chrome 任せ（`font-family` に Hiragino・Noto を並べる既存方式）。

- 枚数: **API ごとに 1 枚** `trace-<連番>-<slug>.png`（`api-<連番>-…` は api-latency の名前なので別の接頭辞にして混ざらないようにする）。幅 1100 px、高さは行数に応じて可変（上限 3000 px）。
- 代表の 1 回の選び方: 3 回のうち `total_ms` の**中央値**の回（仮置き。Q7）。上部の数字は 3 回の平均（内訳カード・集計カード）。
- 行が多いとき: ガント・表とも**時間の長い順に上位 30 件**＋「残り M 件（合計 X ms）」。同じ `label` ＋ `caller` の連続した呼び出しは 1 行にまとめ `×N`（時間は合計、開始は最初）。N+1 は ×N で見える。

```
+--------------------------------------------------------------+
| player/me  POST /api/player/me      トレース 3 回（代表 1 回） |
| 合計 平均 142.3 / 中央値 140.1 ms   判定: 良好                  |
| [#### 平均 ####|        |warn 200|        |slow 500]          |  <- api-latency の result.json があるときだけ
+--------------------------------------------------------------+
| カード: PHP 38ms | SQL 7本 41ms | Redis 12回 6ms 外れ 2         |
|         マスター 5回 3ms 外れ 1 | boot後のその他 54ms | メモリ最大 30MB |
+--------------------------------------------------------------+
| 処理の流れ    0ms        50        100        150ms           |
| [boot  ][routing][  response                  ][terminate]    |  <- 背景色 4 色（区間）
| SQL select sys_deploy…           ■                            |
| Redis GET player_request:{id}   ▪                             |
| master mst:{db}:mst_item:all     ▪(当たり)                    |
| SQL select … ×6                    ■■■■■■                     |
|         |tx begin ......... commit|                           |
+--------------------------------------------------------------+
| 種類 | 文／キーの形 | 呼び出し元(ファイル:行 ← 階層) | 回数 | ms | 結果 |
| SQL  | select …     | app/…Repository.php:62 ← …UseCase.php:40 | 6 | 12.4 | - |
+--------------------------------------------------------------+
```

色は SQL＝青・Redis＝橙・マスター＝緑（api-latency の色定数 `C_*` と衝突しない範囲）。SQL の行数の集計カードは出さない（取れない）。

**PR への貼り方**: api-latency の `attach_to_pr.py` は `<!-- latency:start/end -->`・ブランチ `screenshots/latency-pr-<N>`・`latency/<日時>/` を固定で持つ（確認）。api-trace は同じ流れ（一時 worktree で画像専用ブランチへ push → 本文のマーカー間を置換 → バックアップ）で、`<!-- trace:start/end -->`・`screenshots/trace-pr-<N>`・`trace/<日時>/` を使う。自作は **`scripts/attach_trace.py`**（`attach_to_pr.py` だと api-latency と同名で import が曖昧）。`main()` は `result.json`・ファイル接頭辞（`summary.`・`api-`）・`prbody.build_section`（latency 専用）・コミットメッセージ・tmp 接頭辞が固定なので再利用せず別に持ち、再利用するのは `push_images`・`run`・`backup_path`・`PermissionDenied` だけ。

## 8. スキルの作り（api-latency との共有）

| 案 | 内容 | 長所 | 短所 |
| --- | --- | --- | --- |
| A. import で再利用（**推奨**） | api-trace が `../api-latency/scripts` を `sys.path` に足し、`lib.safety`・`lib.auth`・`lib.client`・`lib.scenario`・`lib.images.find_chrome/to_png`・`lib.prbody`・`attach_to_pr` の関数を使う | コピー無し。api-latency は触らないか、後方互換の小さな追加だけ | api-latency の内部に依存する。api-trace 側の自作モジュールは `tracelib/`（`lib` だと同名で衝突する）。api-latency を消す・動かすと壊れるので、api-trace のテストに import の確認を入れる |
| B. 共通 lib に切り出す | `.claude/skills/_shared/` を作り両方から使う | 依存が対称 | api-latency の全ファイルを動かす大きな変更。skill の置き場の規約が無い（`.claude/skills/` は各スキルが自己完結） |
| C. コピー | 必要な部品を api-trace にコピー | 独立 | 同じ安全装置（localhost 限定・署名）が 2 か所に。直すとき片方を忘れる。リスクが最も大きい |

**推奨は A**（api-latency を壊さず、安全装置を 1 か所に保てる）。必要な api-latency 側の変更は後方互換のみ（仮置き。Q8）:

1. `Client.raw()` が応答ヘッダーを返せない（確認: `(status, parsed, elapsed)` のみ）。`raw_with_headers()` を**追加**し `raw()` は残す。
2. `attach_to_pr.push_images` のコミットメッセージを引数化（既定は今の値）。
3. `prbody.replace_section` の START/END を引数化（既定は今の値。`START`/`END` 定数は残す）。
4. `svg.py` の `_head` / `_text` の公開名を足す（別名）。

`attach_to_pr.py` の `main()`・`prbody.build_section` は変えない。同名衝突を避けるため、api-trace の自作は `tracelib/`・`attach_trace.py`・`trace.py` にする（`report.py` に当たるものは作らない。画像の生成は `tracelib/render.py`・`tracelib/svg_trace.py`で、`trace.py` から呼ぶ）。

**シナリオ JSON は共有**（`api-latency/scenarios/*.json`。書式は変えない）。api-latency の検証は未知のキーを拒否する（確認: `references/scenario.md`）ので、トレース用のキーは足さず、トレースする API は api-trace の引数で選ぶ（12 節 Q9）:

- `--only player/me,friend/list`（シナリオの `name`）
- `--from-result <api-latency の結果ディレクトリ>`: `result.json` の `verdict` が「注意」「遅い」の API だけ（`--include-good` で全部）。
- 既定: 対象の指定が無いときは、シナリオの API 名の一覧を出して終了コード 2 で止まる（全件は `--all` で明示。回数が増えるため、SKILL.md の手順で人に確認する）。
- 判定・警告線・遅い線を画像に重ねるのは `--from-result` のときだけ（Q11）。`--from-result` が無いときは判定を出さない。

配置: `.claude/skills/api-trace/{SKILL.md, references/, scripts/trace.py, scripts/attach_trace.py, scripts/tracelib/, scripts/tests/}`。`.opencode` は `.claude` へのリンクなので追加の作業は無い（確認: `.claude/README.md` で要確認）。`.gitignore` に `.trace-results/` を足す。

## 9. 回数・計測の対象

- 1 API あたり、ウォームアップ 1 回（マスターのキャッシュが外れる 1 回目を、別に見たいときは `--cold` でウォームアップ無し・1 回だけ）＋計測 3 回（仮置き。Q7。イメージに合わせた）。`--runs` / `--warmup` で変えられ、`--cold` を付けると `--runs` / `--warmup` に関わらず 1 回・ウォームアップ無しに上書きする。
- トレース有効時は `debug_backtrace`（深さ 40）を SQL・Redis の 1 回ごとに呼ぶぶん遅くなる。実装後にオーバーヘッドを測るのは**必須**（10 節）。**実測（PR 1・local の docker・テスト環境の同一プロセス内で `auth/login` を 50 回ずつ交互）**: ヘッダー無しの中央値 20.8 ms・平均 21.0 ms に対し、ヘッダー有りは中央値 20.6 ms・平均 21.5 ms（記録した呼び出しは SQL 16・Redis 7・マスター 2 の 25 件、JSON 約 11 KB）。平均で約 +0.5 ms（約 2.5%）で、ばらつきの範囲に近い。ヘッダー無しの軽いリクエスト（`maintenance/status`、約 1 ms）でプロバイダ有り/無しを 300 回ずつ比べた差は 0〜+0.03 ms で、ばらつきの範囲。ヘッダー有りの軽いリクエストは約 +0.45 ms（Redis 接続の確認・保存込み）。呼び出しが数百件になる API ではバックトレースの分がさらに増える（件数の上限は 5000）。
- 取得は 1 回ごとに `X-Latency-Trace: 1` を付けて呼ぶ。トレース中は記録の分だけ遅くなるので、画像の ms は「トレース時」と注記し、**api-latency の統計とは比べない**（同じ API の通常の数字は api-latency の画像を見る）。
- 冪等キー（`X-Unique-Request-Identifier`）は api-latency と同じく毎回新しい UUID。状態が変わる API の前提は、既存シナリオの `before`。

## 10. テスト

| 対象 | 内容 |
| --- | --- |
| サーバー（PHPUnit。Feature） | (1) ヘッダー無しではトレース ID が付かず、リスナーが付かない。(2) ヘッダーありで ID が付き、保存した JSON に SQL・Redis・master_cache・4 区間が入る。(3) **機密が出ない**: ① 実キーで正規化を確かめる: `signup_rate_limit:device:SECRET-DEVICE`・`signup_rate_limit:ip:203.0.113.9`・`client_nonce:SECRET-NONCE`・`idempotency:123:<uuid>:api/x/y`・`unknown_key:SECRET` を Cache に書き、保存 JSON に `SECRET`・IP・nonce・端末 ID が含まれないこと（許可リスト外は `unknown_key:…`）。② バインド値に `secret-xyz` を使った SQL、`DB::raw('c + '.$delta)` や文字列直書きの SQL → 保存 JSON の SQL に値・リテラルが無い。③ 値の入った SET・`Authorization`・`X-Unique-Request-Identifier` が JSON に無い。(4) 登録処理（クラスメソッド）に `production` を渡すとルート・リスナーが登録されず、`local`/`testing` では登録される。`app()->environment()` を書き換えて登録し直す方式にはしない。(5) キーの形の正規化（`mst:` の版 DB 名 → `{db}`、`player_request:{id}` など）。(6) 呼び出し元が絶対パスでない（`app/` 側と `packages/` 側のフレームの両方。後者は repo ルート相対）。(5)(6) と 4.1「束ね方」の規則（Cache イベントと Redis コマンドの二重計上が 1 行になる・`start_ms` の逆算・prefix の突き合わせ・`LARAVEL_START` 未定義のフォールバック・既存接続への `setEventDispatcher`）は、**実装 PR の最初のテストで固定**する(7) 256 KB の上限で `truncated` |
| オーバーヘッド | (8) ヘッダー無しのリクエストで、`DB::getEventDispatcher()` のリスナー数が増えていないこと（件数で固定。時間は測らない＝不安定）。トレース有効時の増分（`debug_backtrace` 含む）は実装後に 50 回で測って 9 節の注記に書く（必須） |
| スキル（unittest。`scripts/tests`。既存と同書式） | 同じ呼び出しの束ね（×N）・上位 30 件＋残り・代表の選び方（中央値の回）・SVG が妥当な XML（`xml.dom.minidom`。既存 `SvgTest` と同じ）・日本語・`<` `&` のエスケープ・JSON スキーマの検証（未知のキーを落とす）・PR 本文のマーカー置換（`trace` のマーカーで二重にならない）・api-latency の import の確認 |
| 既存 | api-latency の既存テストが変わらず通ること（`python3 -m unittest discover -s .claude/skills/api-latency/scripts/tests`）。`make check`（pint・PHPStan・全テスト）を通す |

## 11. 実装の段取り（PR の分け方）

| PR | 内容 | 前提 |
| --- | --- | --- |
| 0（この PR） | この設計 md | 人の承認 |
| 1 | サーバー: `api/app/Debug/LatencyTrace/`（記録・保存・取得ルート）＋テスト。JSON スキーマ（6 節）をこの PR の README にも置き**ここで固定**する | 0 のマージ |
| 2 | api-latency の後方互換の変更（8 節の 1〜4）＋テスト | 0 のマージ（1 と並行可） |
| 3 | スキル: `.claude/skills/api-trace/`（trace.py・画像・PR への貼り付け・SKILL.md・両スキルの使い分けの表・`.gitignore`）。サンプルの画像を PR に貼る | 1・2 のマージ（スキーマは 1 で固定済み） |

境界は JSON スキーマ。PR 3 は、PR 1 のマージ前でも、固定したスキーマのサンプル JSON で画像生成のテストまでは進められる。

## 12. 確認事項（人が決める点）

| # | 問い | 仮置き | 理由 | 別案 |
| --- | --- | --- | --- | --- |
| Q1 | api-latency を拡張せず別スキル `api-trace` にする。名前は | `api-trace` | 人の追加指示。責務が違い、発動語を分けられる | `api-flow`、`api-profile` |
| Q2 | オプトインのヘッダー名 | `X-Latency-Trace: 1`、応答 `X-Latency-Trace-Id` | api-latency の名前と揃う | `X-Trace` |
| Q3 | 置き場と取得ルート | `api/app/Debug/LatencyTrace/`、`POST /api/debug/latency-trace/get`（local/testing のみ・認証なし） | packages は `App\` 参照不可。ルートは本番に登録しない | packages に置く（api 依存を Contract で逆転）。認証つきにする（ログインした本人のトレースだけ） |
| Q4 | 取り出し方 | ID ヘッダー＋Redis に 120 秒保存 | nginx のヘッダーバッファ（設定無し）を超えうる | gzip+base64 のヘッダー（打ち切りあり） |
| Q5 | Redis の「外れ」 | Cache の `CacheMissed` があるものだけ。生コマンドの外れは出さない | 戻り値を見られない | 生コマンドの戻り値を見るラッパー（侵襲が大きい） |
| Q6 | ミドルウェア・UseCase の区間、行ロックの待ち | v1 では取らない。トランザクションの境目だけ印 | フックが無い／既存コードに手を入れる | `_BaseController::execute()` に区間を足す |
| Q7 | 回数と代表 | ウォームアップ 1＋計測 3、`total_ms` の中央値の回 | イメージが 3 回の平均 | 5 回・最も遅い回 |
| Q8 | 部品の共有 | A（import）。api-latency に後方互換の追加 4 点 | 安全装置を 1 か所に | B（共通 lib）、C（コピー） |
| Q9 | トレースする API の選び方 | シナリオは共有。`--only` と `--from-result` で選ぶ | api-latency の検証が未知キーを拒否する。書式を変えない | シナリオに `trace` キーを足す（api-latency の検証と docs を直す） |
| Q10 | SQL の行数の集計カード | 出さない | `QueryExecuted` に行数が無い | PDO のラッパーで取る（侵襲が大きい） |
| Q11 | 判定の線（警告 200 ms・遅い 500 ms）を画像に重ねる | `--from-result` のときだけ（api-latency の既定値のまま） | トレース時は遅くなるので数字の意味が違う | 重ねない |

## 13. 確かめたことと実機の結果

- 確認: Laravel v13.45.0、phpredis 既定、`QueryExecuted`・`CommandExecuted` の項目（終了時の通知で `time` は ms。開始時刻は無い）、Cache イベントは時間を持たず key は prefix なし・Redis コマンド側は prefix 付き、`Redis::enableEvents()` は本体から呼ばれず `Connection::setEventDispatcher` は public、Routing・RequestHandled・Transaction のイベント、`LARAVEL_START` は `api/public/index.php` L6 の `define`（PHPUnit では未定義）、`_BaseMstRepository`・`_BaseSysRepository` のキー形式、`SysDeployRepository::selectSchedule()` は `sys:sys_deploy:schedule` を Redis にキャッシュ（**この設計の初稿の「SQL・要確認」を訂正**）、Redis キーに端末 ID・IP・nonce・冪等キーが入る（`ThrottleSignUp`・`VerifyClientSignature`・`IdempotencyMiddleware`）、SQL の値直書きが実在、`routes/api.php` L53 のグループ、`api-web` は 8090:80 で公開、api-latency の `attach_to_pr.main()` が固定値を持つこと、nginx にバッファ設定が無いこと、`RecordingScenarioSeeder` の環境ガード。
- 実機で確かめた（PR 1。docker・local・phpredis。テストで固定済み）:
  - `setEventDispatcher`: 作成済みの `cache`・`default` 接続に直接渡して、get / set / setex / eval / mget / del / incrby / ロックの `SET NX` の全コマンドが取れた。PHPUnit の `setUp` が先に接続を作っていても取れる。接続名は `config('database.redis')` の `client`・`options`・`clusters` 以外を全部回す。pipeline 経由のコマンドは未確認。
  - phpredis の `parameters` の形: `get` は `[key]`、`setex` は `[key, ttl, 直列化した値]`、`set` は `[key, 値, {"0":"NX","EX":5}]`、`mget` は `[[key, key]]`、`eval` は `[script, [KEYS…, ARGV…], numKeys]`。キーは `config('cache.prefix')`（`nexus-cache-`）付きで、phpredis の option の prefix は入らない。
  - 発火順は **Redis コマンド → Cache イベント**（get → `CacheMissed`/`CacheHit`、setex → `KeyWritten`）。`remember` の外れは GET → MISS → SQL → SETEX → `KeyWritten`。4.1 の束ねは、Cache イベントを受けたときに同じキーの直近の未吸収の Redis コマンドの行を Cache の行に置き換える方式で実装した（探す範囲は末尾から 200 件）。
  - `Cache::add` は EVAL（`exists` + `setex` の Lua）で、**`KeyWritten` が出ない**ので `EVAL` だけの 1 行になる。ロックの解放（EVAL）も同じ。ロックの取得は `SET key owner NX EX`。
  - `mget`（`Cache::many`）は 1 コマンドに Cache イベントが複数出る。時間は最初のキーの行だけに持たせ、2 つ目以降は `ms: 0` の行にする（二重に数えない）。
  - 許可リストの追加分（実コードを grep）: `throttle_auth:{name}:ip:{ip}` / `…:credential:{hash}`、`throttle_public_read:{name}:ip:{ip}`（RateLimiter のため末尾に `:timer` が付く）、`maintenance:status:cache`、`billing:idempotency:{id}`、`billing:google_play:access_token:{hash}`、`billing:app_store:jwt:{hash}`、`signup_rate_limit:*:ttl`、`sys:` の `deploy_key:{…}` / `id:{…}`。許可リスト外は、先頭が `[a-z][a-z0-9_]*` のときだけ `先頭:…`、それ以外は `…` だけ。一覧と出どころは `api/app/Debug/LatencyTrace/README.md`。
  - 実 HTTP（nginx・FPM）: ヘッダー付きで `X-Latency-Trace-Id` が付き、取得ルートが 4 区間・Redis・SQL・呼び出し元入りの JSON を返す。ヘッダー無しでは付かない。
- 安全装置（PR 1 で追加）: 記録の失敗（リスナー・開始・保存）は握りつぶし、ヘッダー付きのリクエストを 500 にしない。`calls`・`tx` は 5000 件で打ち切り `truncated: true`。
- 未確認: `.opencode` の扱い（PR 3）。
