# api-trace 設計（1 リクエストの処理の流れを画像にする新スキル）

開発ツールの設計なので 1 ファイル（他の `docs/design/*/` の api.md・db.md・sequence.md の構成は取らない）。

`.claude/skills/api-trace/`（新規）の設計。1 つの API 呼び出しの中で起きたこと（SQL・Redis・マスターのキャッシュ・区間）を記録し、1 枚の画像にして PR に貼る。**設計のみ**（コードは次の PR）。サーバー側の記録（PR 1・#111）・api-latency の拡張（PR 2・#112）・スキル（PR 3・#113）は実装・マージ済みで、実機で確かめた結果を 13 節に反映した。**追記（PHP の処理時間の可視化）**: SQL・Redis・マスター以外の PHP の処理がどこで遅いかを見つけるため、4.4（隙間の帰属。スキル側だけ）と 4.5（区間 span の計測。サーバー側の追加）、6.1（schema 2）、7.1（画像）、10.1（テスト）、11 節の PR 3〜5、Q12〜Q17 を足した。これも設計のみ。

- 既存スキル: `.claude/skills/api-latency/`（API ごとの応答時間の統計と画像。**変えない**）
- 凡例: 「確認」= このリポジトリのコード・`api/composer.lock`・`api/vendor`（Laravel v13.45.0）を読んで確かめた。「仮置き」= AI の既定案（人が決める。12 節に一覧）。「要確認」= 読んでも確かめられず、実装時に実行で確かめる。

## 1. 目的と対象外

| | 内容 |
| --- | --- |
| 目的 | 「遅い」の原因（SQL の本数・N+1・マスターのキャッシュ外れ・Redis の回数）を、リクエスト 1 回の時系列で見せる。PR に画像で貼れる |
| 対象外 | 統計（平均・p95）・判定（api-latency の担当）。本番・QA の計測（local / testing 限定）。EXPLAIN。負荷試験。PHP の関数単位のプロファイル（Xdebug 等は入れない。ただし処理の隙間・区間ごとの PHP の時間は 4.4・4.5 で扱う）。SQL の行数（4.1 の理由で出せない） |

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
| ミドルウェア・UseCase 単位 | 初版では**取らない**（Q6）。**追記: 4.5 で opt-in の区間として取る設計を足した**（Q13） | ミドルウェアの入り口・出口にフックが無く（グローバルに足すと全ミドルウェアを触る）、UseCase は `_BaseController::execute()` に記録の呼び出しを足すことになる。まず SQL・Redis の位置から見分けられるかを使ってみて決める。入れるなら次の PR で |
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

### 4.4 隙間の帰属（A。スキル側だけで出す）

**問い**: SQL・Redis・マスターの呼び出しに入らない時間を、どのロジックが使ったかを見つける。

**使うもの**: schema 1 の `sections`・`calls[].start_ms`/`ms`/`caller`/`stack`（6 節）だけ。**サーバーの変更は無い**（`api/app/Debug/LatencyTrace/` は触らない）。実装は `tracelib/` に隙間の計算を足す新しい PR（11 節の PR 3a。`tracelib/` には隙間の計算がまだ無い。確認: #113 の `model.py`・`render.py`・`svg_trace.py`）。

**この時間の中身**: 隙間は「PHP の処理」だけではなく、**PHP ＋ 未計測**の合計。`BEGIN`/`COMMIT`（`QueryExecuted` が出ない場合）・遅延接続・`flush`・ハイドレート・記録自体のオーバーヘッドが含まれうる。画像・表では「PHP」でなく**「処理（PHP＋未計測）」**と書く。

**計算の規則**（`response` 区間 `[R0, R1]` について）:

1. 対象の呼び出し: 全 `calls` を `start_ms` 昇順（同値は元の順）に並べる。`calls` は `boot`・`routing`・`terminate` にも存在する（`sample-trace.json` の先頭は `boot` 内）。**`response` 区間でクリップ**する: 各呼び出しの `[start, end]`（`end = start_ms + ms`）を `[R0, R1]` に切り、切った後の長さが 0 以下なら隙間の計算から外す。境目をまたぐ呼び出し（`R0` より前に始まる・`R1` より後に終わる）は、**区間内に入った部分だけ**を数える（元の `ms` は表の呼び出しの行にそのまま残す）。`terminate` 内の呼び出し・隙間は 4.4 の対象外（区間そのものの時間として出す）。
2. `cursor` の初期値は `R0`。呼び出しごとに、`start' = max(start, cursor)`、`end' = min(end, R1)`、**`start'` が `cursor` より大きければ `cursor 〜 start'` が隙間**（**次の呼び出しの手前**）。**実効 ms ＝ `max(cursor, end') − start'`**（呼び出しが `cursor` を進めた分。**常に 0 以上**。完全に入れ子の呼び出しは `end' < cursor` なので 0）。そのあと `cursor = max(cursor, end')`。例: 区間 `[0, 100]`、A `[10, 50]`、B `[20, 30]`（A の入れ子）、C `[60, 70]` → A: 隙間 10・実効 40（cursor 50）、B: `start'=50`・`end'=30` で実効 `max(50,30)−50 = 0`（隙間なし）、C: 隙間 10・実効 10（cursor 70）、最後の呼び出しの後 30。合計 10+40+0+10+10+30 = 100 ＝ `R1−R0` で、隙間と実効が打ち消し合う。`end' − start'` をそのまま使うと B が −20 になるので使わない。表の呼び出しの行・「呼び出しの合計」は元の `ms`（A 40・B 10・C 10 のまま）、**恒等式・PHP 全体・カードの比率は実効 ms** を使う（使い分け: 元の `ms` ＝ その呼び出しにかかった時間、実効 ms ＝ `response` 区間を重複なく占めた時間）。
3. 最後の呼び出しの後（`cursor 〜 R1`）は下の「最後の呼び出しの後」。

| 隙間 | 範囲 | 帰属先 |
| --- | --- | --- |
| 呼び出しの間・区間の先頭 | 上の規則 2 の `cursor 〜 start'` | **次の呼び出しの帰属先**（自分の時間）。`stack` の各要素には「含む」時間として積み上げる |
| 最後の呼び出しの後 | `cursor 〜 R1` | 帰属先なし。別枠「応答作成（最後の呼び出し以降）」（下） |
| 他の区間 | `boot`・`routing`・`terminate` | 隙間として扱わない（区間そのものの時間） |

**帰属先（呼び出し元）の決め方**: 次の呼び出しの `caller` が**基底クラスのフレーム**（`packages/` 配下、またはファイル名が `_Base` で始まるもの）のときは、`caller` ではなく `stack` を先頭から見て**最初の業務フレーム**（`app/` 配下で `_Base` で始まらないもの）を帰属先にする（例: `master_cache` の `caller` は `packages/nexus-core/src/Repositories/Master/_BaseMstRepository.php:62` で、本当の呼び出し元は `stack[0]` の `app/Repositories/Master/MstItemRepository.php:15`）。見つからなければ `caller` を使う。それも null なら「呼び出し元不明」。`stack` への積み上げも、業務フレームより上の要素だけにする。

- 0.05 ms 未満の隙間は「微小」にまとめ、帰属先ごとの行にしない（仮置き。Q12）。
- 帰属は**推定**（画像・表に「推定」と注記）。前のクエリの結果のハイドレート、呼び出し元より上位のロジック（`stack` は 3 フレームまで）が混ざりうる。確実に分けるには 4.5 の区間を使う。
- 表示上の集約単位は**クラス（ファイル名の末尾）**。行の詳細は `ファイル:行`（絶対パスは元から出ない）。

**最後の呼び出しの後の扱い（決め）**:

- schema 1 では、**帰属せず別枠**「応答作成（最後の呼び出し以降）」とする。最後の呼び出しの呼び出し元へ寄せると、Response 組み立て・JSON 化・ミドルウェアの戻りがリポジトリの時間に見えて誤る。
- **`truncated: true`（`calls` を後ろから落とした）のときは、別枠にしない**。落ちた呼び出しの時間が「応答作成」に混ざるので、「呼び出しが打ち切られたため、最後の呼び出しの後は求められない」という**警告**を出し、規則 2 の隙間も打ち切り位置までに限る。
- schema 2 では、`controller` 区間の自分の時間（self）から出る（4.5）。この別枠は区間の外の時間だけになる。

**恒等式（テストで固定）**: `response 区間の長さ = 実効 ms の合計 + 帰属した隙間の合計 + 微小の合計 + 応答作成`。値は 2 桁に丸めて保存されるので、**許容誤差は ±0.01 ms × 項の数**（テストは `assertAlmostEqual(delta=0.01*項数)`）。`boot 後のその他`（4.2 の内訳カード）は `routing + response の隙間・応答作成 + terminate` に分解して出す。

### 4.5 区間（span）の計測（B。サーバーの変更あり）

4.1 の「ミドルウェア・UseCase 単位は取らない」を、**opt-in の区間として取る**ことに改める（Q6 を更新。Q13）。実装は新しい PR（11 節の PR 4 以降）。

#### 4.5.1 Laravel で取れる範囲（確認 = 読んだコード／要確認 = 実装時に実行で確かめる）

| 対象 | 取り方 | 範囲・制約 |
| --- | --- | --- |
| 起動・ルート・応答・後処理 | 既に取っている 4 区間（4.1） | 変更なし |
| ルートのミドルウェア | Laravel の Pipeline に入口・出口のイベントは無い（要確認: `Pipeline`・`Router::runRouteWithinStack`）。**`RouteMatched` のとき、local/testing のヘッダー有りのリクエストだけ、ルートのミドルウェア一覧を `TracedMiddleware:{元のクラス}` に差し替える**（元のミドルウェアをコンテナから作って `handle` を包み、`terminate` も中継する。パラメータ `throttle:60,1` は区間のラベルに出さない）。`RouteMatched` が `gatherMiddleware` より前に発火することは要確認 | **グローバルミドルウェア**（ルート決定の前）は包めず、`response` 区間の先頭の自分の時間に入る（`ResolveMasterVersion` 等はルートのミドルウェアなので入る）。差し替えは `route:list` に影響しないよう、そのリクエストのメモリ上のルートだけに行う。失敗したら差し替えずに通す |
| Controller・UseCase | `_BaseController::execute()`（確認: `callable $useCase` を受けて JSON にする唯一の入口）の前後に区間を足す。`controller` 区間のラベルは `static::class::execute`（常に取れる）。`usecase` 区間は、クロージャの `ReflectionFunction::getClosureUsedVariables()` に `_BaseUseCase` のインスタンスが**あるときだけ**、そのクラス名（`::class` だけ。値・引数は読まない）で足し、**無ければ `usecase` 区間は作らない**（`getClosureThis` は見ない。決め）。実際の Controller（`api/app/Http/Controllers`）には `$this->execute(` が 64 か所（20 ファイル）あり、**51 か所は `fn () => $useCase->handle(…)`（44）、`function () use ($useCase …)`（5）、`MailboxController` の `use ($request, $useCase)`（2）で取れる**（grep で数えた）。残り 13 か所は `fn () => $this->xxxUseCase->handle(…)`（7）・`function () use ($request)`（5）・`match`（1）で取れず、`controller` 区間だけになる（Q14）。要確認: アロー関数の自動キャプチャが `getClosureUsedVariables` に含まれること | `_BaseUseCase` には `handle()` の入口が無く（`handle` のシグネチャは UseCase ごとに違う。確認: 基底は `UseCaseTrait` を使うだけ）、各 UseCase を触らずに入口・出口を取るにはこの方式になる。`controller`（`execute` 全体。`response()->json()` を含む）の中に `usecase`（`$useCase()` だけ）を入れ子で置くので、**`usecase` があるとき `controller` の自分の時間 ＝ 応答作成（JSON 化）**。取れない 13 か所では `controller` の自分の時間に UseCase の処理も入る |
| トランザクション | `UseCaseTrait::executeWithTransaction()`（確認）の前後。区間 `transaction`（ラベル `static::class::executeWithTransaction`） | `TransactionBeginning`/`Committed`（4.1 の印）とは別に、コールバックの実行時間を持つ 読み取り専用の API（`executeReadOnly()`）では transaction 区間も BEGIN/COMMIT の別枠も出ない（transaction 区間は `executeWithTransaction()` の前後だけ） |
| マスター・sys のリポジトリ | `queryOrMemory()` の実体は **`packages/nexus-core` の `Nexus\Core\Repositories\Master\_BaseMstRepository`・`…\System\_BaseSysRepository`**（確認）。区間 `repository`（ラベル `static::class::メソッド名`）を足すには packages を触る必要があり、`SpanProbe` を packages 側に置く（4.5.2 の決め） | 個別のリポジトリのメソッド（`Shard` 系など）は共通の入口が無い |
| Service・個別のメソッド | 共通の基底が無い。**人が必要な所にだけ `SpanProbe::run('Class::method', fn)` を足す**（opt-in）。自動でのプロキシ生成・全クラスのラップはしない（侵襲が大きい） | 入れる対象は Q14 |
| PHP の関数単位 | 対象外（1 節）。将来案: Excimer 等のサンプリングで関数単位の割合だけ出す。今回は設計しない | |

#### 4.5.2 フックの入れ方（本番に影響しない・無効時はほぼコストゼロ）

- **`SpanProbe` の置き場（決め）**: `packages/nexus-core/src/Tracing/SpanProbe.php`（namespace `Nexus\Core\Tracing`）。`queryOrMemory` の実体が `Nexus\Core` にあり、packages から `App\` は参照できない（`PackageIndependenceTest`。確認）ため、`App\Debug\LatencyTrace` が packages 側の `SpanProbe` にハンドラを差す向きにする（app → packages は許される向き）。`app/Support/` は存在しない（確認）ので作らない。`SpanProbe` は `App\` を参照しない静的なハンドラの入れ物で、ハンドラは既定 `null`。**本番のコードが参照するのは `SpanProbe` だけ**で、`App\Debug\LatencyTrace` は参照しない（4.3 の「`app/Debug` の外から参照しない」テスト (2) と `LatencyTraceIsolationTest` を保つ）。別案（packages を触らず、`app/` 側のラッパーだけで区間を足す）は、リポジトリの共通の入口に届かないので採らない。
- `SpanProbe::run(string $label, Closure $fn)`: ハンドラが `null` なら `return $fn();` だけ（コストは静的プロパティの読み出し 1 回と分岐 1 回）。ハンドラがあるときは `enter` → `try { return $fn(); } finally { leave }`。`_BaseController::execute()` は既に closure を持つので新しい closure を作らない。
- **ハンドラを入れるのは、`LatencyTraceServiceProvider` が登録済み（local/testing）で、かつヘッダー `X-Latency-Trace: 1` のリクエストの `begin()` のときだけ**。本番は登録しないので常に `null`。local でヘッダー無しのリクエストも `null`。`finish()` で必ず `null` に戻す。**ヘッダー無しのリクエストの先頭でも `null` に戻す**（前のリクエストのハンドラが残らない。常駐プロセス対策）。PHPUnit は `tearDown` で reset する（`SpanProbe::reset()` を公開）。
- `enter`/`leave` は例外を握りつぶす（記録の失敗でリクエストを壊さない。4.3 の安全装置と同じ）。包んだ処理の例外は `finally` を通ってそのまま上へ出る。**例外のメッセージ・戻り値・引数は記録しない**。
- **時計**: 区間は `hrtime(true)` で測るが、既存の `calls[].start_ms` は `microtime(true)` 起点なので、**`begin()` で `microtime(true)` と `hrtime(true)` を対に取り**、区間の `start_ms` は「`begin` 時の `microtime` 起点の値 ＋ (`hrtime` − `begin` 時の `hrtime`) を ms にした値」で出す（両者のずれを持ち込まない。**対は連続して取る**: `begin()` の `$now`（microtime）の直後に hrtime を取り、間に uuid 生成・`activate()` などを挟まない。挟むとその時間 δ（実機で最大約 1.1〜1.25 ms）だけ区間の時刻が `calls` より早くずれ、tx の印〔最後の COMMIT〕が transaction 区間の終点より後に来た。同じ理由で、呼び出しの end 時刻〔`stamp`〕は `debug_backtrace` を取る**前**に取る〔後だと backtrace の時間が直前のすきまに入る〕。これで `php_self` の恒等式と `calls[].span` の包含関係〔呼び出しの `[start, end]` が区間の `[start, end]` に入る〕が守られる。2 桁丸めの ±0.01 ms は許容）。
- 1 回の区間のコスト: `hrtime` 2 回と配列の追加のみ（`debug_backtrace` は呼ばない。区間のラベルは呼び出し側が渡す文字列）。実装後にオーバーヘッドを 50 回で測り、9 節の注記に足す（必須）。
- 区間は `enter` で `id`（連番）を採り、`leave` で時間を確定する。開いている区間のスタックの先頭が `parent`。0.05 ms 未満で、子の区間も呼び出しも持たない区間は `leave` で**捨てる**（ループ内で何千回も呼ばれる Service で件数と JSON が膨らむのを防ぐ。`id` は欠番になってよい）。**終了時（`finish()`）に閉じていない区間**（`exit`・致命的エラー）は、その時刻で閉じて `ms` を確定し、`truncated: true` にする。`terminating` が走らず保存されないものは記録しない（握りつぶす）。

#### 4.5.3 ラベルの正規化（許可リスト方式。4.3 の `KeyNormalizer` に揃える）

- ラベルは **`クラスの FQCN（先頭の `App\` は外す）` ＋ 任意で `::メソッド名`** だけ。呼び出し側は文字列定数か `static::class`・`__METHOD__` を渡し、**値・ID・パス・引数は渡さない**。
- 保存前に検証: `^[A-Za-z_][A-Za-z0-9_\\]*(::[A-Za-z_][A-Za-z0-9_]*)?$` に合い、かつ先頭の名前空間が許可リストにあるものだけ。許可リスト（実態に合わせて確定。実装時に `api/composer.json`・`packages/*/composer.json` の psr-4 を grep して補う）: **`App\`（`App\Http\`・`App\Domain\*\Services\`・`App\Repositories\` など配下すべて。保存時は先頭の `App\` を外す）**、**`Nexus\Core\`**、**`NexusSecurity\`**、その他 `packages/nexus-*` の psr-4 の名前空間（`Nexus` で始まるもの。FQCN のまま）。**先頭が `App\` でない FQCN は、許可リストにあればそのまま、無ければ（`Illuminate\`・`Symfony\` 等）先頭 1 セグメント＋`…`**（`KeyNormalizer` の許可リスト外と同じ）。例: `class@anonymous…` → `(anonymous)`、closure → `{closure}`、`/Users/…` を含む → `…`。
- ミドルウェアは、クラス名か別名（`auth.token` 等）の**`:` より前だけ**（パラメータは出さない）。
- 区間にはファイル・行・`caller` を**持たせない**（絶対パス・相対パスとも出さない）。ラベルで足りる。バインド値・Redis の値・ヘッダー・`CLIENT_SECRET`・端末 ID・IP・`Authorization` を読まない原則（4.3）はそのまま。

#### 4.5.4 遅い区間の見つけ方・比率（計算はスキル側）

- 区間の **自分の時間（self）** ＝ 区間の `ms` − 直接の子の区間の `ms` の合計。**PHP の自分の時間（php_self）** ＝ self − その区間を `span` に持つ呼び出し（SQL・Redis・マスター）の実効 ms の合計（**重なりは 4.4 の規則 2 で除いた実効 ms を使い、それでも負なら 0 にクランプ**する。2 桁丸めの誤差の分）。**遅いロジックの順位は php_self の降順**（SQL 等が遅いのは呼び出しの表で見えるため、ここは PHP のロジックを見る）。表には self（IO 込み）も並べる。
- **transaction 区間の BEGIN／COMMIT の別枠（4.5.4 の追加。実機で php_self の主因が PHP のロジックではなかったため）**: transaction 区間の php_self の中身は主に BEGIN フェーズ（`runTransaction` が system と shard の全接続で `beginTransaction()`。接続確立を含む）と COMMIT フェーズで、PHP のロジックではない。tx の印（`begin`/`commit`/`rollback`。接続名は印に無い）の順序で分ける: **BEGIN フェーズ ＝ 最初の begin の印〜最後の begin の印**、**COMMIT フェーズ ＝ 最初の commit の印〜最後の commit の印**（それぞれ、区間の中の呼び出し・子の区間の時間は除いた PHP だけの時間）。区間の `php_self` からこの 2 つを**移して**別枠（`begin_ms`・`commit_ms`）にし、残りを `php_self`（PHP のロジック）とする。別枠は php_self（BEGIN/COMMIT を除いた値）を超えない。印は、それを含む最も深い transaction 区間（`start_ms <= 印 <= end_ms`）に割り当てる（終点より後の印は区間の外で、どこにも付けない。以前あった 0.3 ms の許容は、時計を直したので不要になり外した。実機で再トレース〔2026-12-07〕して印が区間内に収まることを確認した）。**次のときは別枠を作らず従来のまま**: begin か commit が無い・rollback がある・begin の印が commit の印の後にある（begin→commit の順でない）。**区間の外の印は、どの区間にも付けず捨てる**（残りの印があれば別枠は作る。印に接続名・区間 id が無く、どの transaction 区間のものか決められないため。時計を直した後は印が区間内に収まる前提）。BEGIN の接続ごとの内訳は印に接続名が無いので出さない（フェーズ合計だけ）。**別枠は下限**: フェーズは「最初の印〜最後の印」なので、印が BEGIN/COMMIT の完了後に発火するなら、最初の接続の BEGIN・最初の COMMIT の往復は含まれない（発火順は未確認）。ガントの濃い帯は別枠を含み、表の php_self は別枠を除く。
- **PHP 全体** ＝ `response` 区間の長さ − `response` 内の呼び出しの**実効 ms の合計**（4.4 の規則 2。元の `ms` の合計ではない。入れ子で二重に引かないため）。各区間の「PHP に占める比率」＝ php_self ÷ PHP 全体（区間の外の時間は 4.4 の規則で別行）。`boot`・`routing`・`terminate` は分母に入れず別に出す（仮置き。Q15）。
- 目印: php_self が **1 ms 以上かつ PHP 全体の 5% 以上**の区間に「要注意」を付ける（判定ではなく目印。仮置き。Q16）。この php_self は **BEGIN/COMMIT の別枠を除いた値**（PHP のロジックと誤読させないため。順位・比率も同じ）。
- 恒等式（テストで固定）: `Σ php_self ＋ Σ（BEGIN＋COMMIT の別枠）＋ 区間の外の時間（4.4 の規則）＝ PHP 全体`（別枠が無ければ従来の式）。 区間の長さは `response` 区間 `[R0, R1]` で切った値で数える（区間が `R0` の前から始まる・`R1` の後に終わる場合）。`span` 付きの呼び出しが区間の `[start, end]` を（時計の対の取り方の ±0.01 ms 程度）はみ出すことは丸め誤差とみなし、区間の外の時間への影響は補正しない。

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

### 6.1 schema 2（spans の追加。PR 4 で固定）

schema 1（上）に**キーを足すだけ**で、既存のキーの名前・意味・単位は変えない。

```json
{
  "schema": 2,
  "spans_truncated": false,
  "spans": [
    {"id": 2, "parent": null, "kind": "controller", "label": "Http\\Controllers\\Player\\PlayerController::execute", "start_ms": 30.0, "ms": 90.0},
    {"id": 3, "parent": 2, "kind": "usecase", "label": "Domain\\Player\\PlayerMeUseCase::handle", "start_ms": 30.5, "ms": 80.0},
    {"id": 4, "parent": 3, "kind": "transaction", "label": "Domain\\Player\\PlayerMeUseCase::executeWithTransaction", "start_ms": 40.0, "ms": 60.0}
  ],
  "calls": [
    {"kind": "sql", "start_ms": 50.0, "ms": 1.8, "span": 4}
  ]
}
```

- 追加するのは、trace 直下の `spans`（配列。**`id` 昇順＝開始順**）・`spans_truncated`（bool）と、`calls[].span`（その呼び出しの時点で開いていた最も内側の区間の `id`。無ければ null）。`kind` は `middleware`（**PR 4b で足すまで出ない**。例には入れない）/ `controller` / `usecase` / `transaction` / `repository` / `custom`。`parent` は `id`（null＝最上位）。`id` は欠番を許す。
- **schema の上げ方**: キーの追加だけなら `schema` を 1 つ上げ、読む側は既知のキーだけ使う（クライアントは今も未知のキーを落とす。6 節）。名前・意味・単位を変える・消すときは別の上げ方（下の移行を設計してから）。**`schema: 2` で保存する条件（決め）**: 既存のトレース有効条件（local/testing ＋ `X-Latency-Trace: 1`。4.3）に加え、**`SpanProbe` のハンドラが入っている（PR 4 のコードが有効）ときは常に `schema: 2`**（`spans` が空でも 2）。別のヘッダー・設定は足さない（4.5.2 のとおりヘッダー有りの全リクエストでハンドラを入れるため、ヘッダー有り＝ schema 2）。ハンドラが入らない（本番・ヘッダー無し・PR 4 より前）ときは今と同一の schema 1。したがって**現行の `model.py`（schema 1 だけ読む）は PR 4 のあとはヘッダー有りの全トレースを拒否する**ので、3b が PR 4 の必須の前提になる（11 節）。
- **後方互換**: 読む側は `schema` が 1 でも 2 でも読む。`spans` が無い・空なら 4.4 の隙間の帰属だけで描く。**現行のクライアントは食い違う**: `tracelib/model.py` は `schema != 1` で `TraceFormatError` にし（`sanitize_trace`・`load` とも。確認）、未知のキー（`spans`・`calls[].span`）は落とす。したがって **schema 2 の読み込みへの変更は B のスキル側（PR 5）で行う**（`SCHEMA` の単一値を読める集合 `{1, 2}` にし、未知の新しい値は `spans` を無視して警告に変える）。この `model.py` の変更だけを **PR 3b として切り出し、PR 4 より前にマージする（必須。PR 4 の前提）**。A の PR（3a）は schema 1 のままで `model.py` を変えない。`sample-trace.json` は schema 1 のまま残し、schema 2 のサンプル（`sample-trace-spans.json`）を**別ファイル**として足してテストで固定する。README（schema 1 の正本）と `sample-trace.json` のキーの一致テストは今のまま、schema 2 のサンプルは README の schema 2 の節との一致を別のテストにする（schema 1 のテストを壊さない）。
- **サイズ**: 上限 256 KB（`TraceStore::MAX_BYTES`。5 節）は変えない。**`spans` を落とす処理は `TraceStore` に新規で足す**（今は `calls` を後ろから落とす実装だけ。確認: `TraceStore.php`）。超えたときは次の順で落とし、落としたら `truncated: true`（spans を落としたら `spans_truncated: true` も）にする: ① 0.05 ms 未満の葉の区間（記録時にも捨てる。4.5.2）→ ② 呼び出しを後ろから（今の方式）→ ③ 区間を後ろから**葉だけ**（親を先に落とさない）。**葉の区間を落とすときは、その区間を `span` に持つ呼び出しの `span` を親の `id` に付け替える**（親が null なら null）。**`calls` が空でも 256 KB を超える場合**は ③ を続け、最後は最上位の区間だけが残る（それでも超える異常な場合は `spans: []` にして保存を続ける。保存は失敗させない）。区間は 1 件約 100 B で、件数の上限を **2000**（`calls`・`tx` の 5000 と別。仮置き。Q17）。
- **閉じていない区間**は `finish()` で閉じ、trace 直下の `truncated: true` で表す（区間ごとの `truncated` キーは持たない）。
- 機密: ラベルは 4.5.3 の許可リストを通ったものだけ。区間にも値・パス・引数のフィールドは**スキーマに無い**（クライアントも未知のキーを落とす）。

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

### 7.1 画像の追加（隙間・区間。A は PR 3、B は PR 5）

**A（schema 1 でも出る。4.4）**

- タイムライン: 呼び出しの間（帰属した隙間）を **「PHP」の帯**（灰色。SQL 青・Redis 橙・マスター緑・api-latency の `C_*` と衝突しない色）で描く。最後の呼び出しの後は別の薄い帯「応答作成」。0.05 ms 未満の隙間は帯にしない。
- 一覧: 種類 **「処理（呼び出しの間）」** の行を、呼び出し元ごとに 1 行（呼び出し元＝クラス ＋ `ファイル:行`、回数＝隙間の数、ms＝合計、「推定」の注記）。同じ呼び出し元の連続は `×N` に束ねる（7 節の規則）。
- **呼び出し元別の合計**（表の下の小さな表、上位 10 件）: クラス・自分の時間（隙間の合計）・含む時間（`stack` で積み上げ）・PHP 全体に占める比率。
- カード: 「PHP」を「隙間（帰属）X ms ／ 応答作成 Y ms ／ ルート決定 ／ 後処理」に分けて出す（4.4 の恒等式）。
- 上位 30 件のルール（7 節）は隙間の行にも同じ（時間の長い順）。

**B（schema 2 のときだけ。4.5）**

- タイムラインを**入れ子の区間**にする: 区間を行にし、深さ（`parent` をたどった数）でインデントする。区間の帯は紫系（区間ごとに濃さを変えない）、その行の下に、`span` を持つ呼び出し（SQL・Redis・マスター）の印を重ねる。行の順は開始順（深さ優先）。深さが 6 を超える区間は親にまとめる。
- 区間の自分の時間（php_self）の帯だけ濃く塗る（子の区間・呼び出しの時間は薄く）。「遅いのはどの区間の自分の時間か」が帯の濃さで見える。
- 一覧の先頭に **「遅い区間（PHP の自分の時間の降順、上位 10 件）」**: ラベル・（transaction 区間は **BEGIN / COMMIT ms を別の列に併記**。4.5.4。順位・目印は別枠を除いた php_self）・php_self・self（IO 込み）・PHP 全体に占める比率・要注意の目印（4.5.4）。この表があるとき、4.4 の「処理（呼び出しの間）」の行は**区間の外の時間だけ**にする（区間の中は測った値があるため、推定を出さない）。
- ガント下端の tx の印（schema 2 のとき。schema 1 は従来どおり印ごとのラベル）: 線は印ごとに残し、ラベル（`tx begin` など）は、**同じ種類の印が近接して重なるときは 1 つにまとめる**（`tx begin ×7`。位置は先頭の印）。種類が違うラベルが重なるときは後のラベルを省く（rollback は優先して残す）。右端ではみ出すラベルは左へ寄せる。重ならなくなるまで繰り返す（幅は文字数からの見積もり。テストで固定）。
- 行が多いとき: 上位 30 件の規則に従うが、**残す行の親は必ず残す**（親が消えると入れ子が崩れるため）。同じラベル・同じ親の連続した区間は `×N` に束ねる。
- 高さの上限 3000 px は変えない。入れ子で行が増えるので、上位 30 件を区間・呼び出しの合計で数える。
- **実装での決め（PR 5）**: 束ねる（×N）のは**子を持たない区間だけ**（子を持つ区間を束ねると入れ子が崩れるため）。span を持つ呼び出しは行にせず区間の行に印を重ね、行として数えるのは区間と、区間の外の呼び出しだけ。残す行は ms の長い順の上位 30 件に、その祖先を足したもの（祖先のぶん 30 を超えうる）。「遅い区間」表は php_self が 0 の区間を出さず、×N に束ねた合計で順位・比率・目印を付ける。濃い帯は「区間の時間から子の区間・呼び出しの時間を引いた残り」の時間帯。深さ 6 超の子孫は、その php_self・呼び出しを深さ 6 の行に足す。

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

**追記（4.4・4.5・7.1 の影響）**: 隙間の計算・入れ子の描画・schema 2 の読み込みは `tracelib/` に自作し、**api-latency への追加の変更は無い**（上の 1〜4 のまま）。使う `svg.py` の部品は `head`・`text`で足りる（帯・入れ子の行は `tracelib/` で描く）。色（PHP の灰・区間の紫）は `tracelib/` の定数にし、api-latency の `C_*` と衝突しないことをテストで確かめる。

配置: `.claude/skills/api-trace/{SKILL.md, references/, scripts/trace.py, scripts/attach_trace.py, scripts/tracelib/, scripts/tests/}`。`.opencode` は `.claude` へのリンクなので追加の作業は無い（確認: `.claude/README.md` で要確認）。`.gitignore` に `.trace-results/` を足す。

## 9. 回数・計測の対象

- 1 API あたり、ウォームアップ 1 回（マスターのキャッシュが外れる 1 回目を、別に見たいときは `--cold` でウォームアップ無し・1 回だけ）＋計測 3 回（仮置き。Q7。イメージに合わせた）。`--runs` / `--warmup` で変えられ、`--cold` を付けると `--runs` / `--warmup` に関わらず 1 回・ウォームアップ無しに上書きする。
- トレース有効時は `debug_backtrace`（深さ 40）を SQL・Redis の 1 回ごとに呼ぶぶん遅くなる。実装後にオーバーヘッドを測るのは**必須**（10 節）。**実測（PR 1・local の docker・テスト環境の同一プロセス内で `auth/login` を 50 回ずつ交互）**: ヘッダー無しの中央値 20.8 ms・平均 21.0 ms に対し、ヘッダー有りは中央値 20.6 ms・平均 21.5 ms（記録した呼び出しは SQL 16・Redis 7・マスター 2 の 25 件、JSON 約 11 KB）。平均で約 +0.5 ms（約 2.5%）で、ばらつきの範囲に近い。ヘッダー無しの軽いリクエスト（`maintenance/status`、約 1 ms）でプロバイダ有り/無しを 300 回ずつ比べた差は 0〜+0.03 ms で、ばらつきの範囲。ヘッダー有りの軽いリクエストは約 +0.45 ms（Redis 接続の確認・保存込み）。呼び出しが数百件になる API ではバックトレースの分がさらに増える（件数の上限は 5000）。**実測（PR 4・同じ方式。区間あり＝schema 2）**: ヘッダー無しの中央値 17.0 ms・平均 17.4 ms（2 回目 16.9 / 17.2）に対し、ヘッダー有りは中央値 17.0 ms・平均 17.5 ms（2 回目 17.0 / 17.4）。差は平均で +0.03〜+0.2 ms でばらつきの範囲（区間 6 件・呼び出し 25 件、JSON 約 12.1 KB。PR 1 の約 11.1 KB より約 1 KB 増）。ヘッダー無しの軽いリクエスト（`maintenance/status`）を 300 回ずつ、PR 4 の前後（`SpanProbe` 追加の有無）で比べた中央値は 1.66〜1.71 ms と 1.68〜1.70 ms で、差はばらつきの範囲。`SpanProbe` の無効時の 1 回（enter＋leave）は約 0.2 µs、空のハンドラを差したときは約 0.5 µs（PHP のみの微小計測）。
- 取得は 1 回ごとに `X-Latency-Trace: 1` を付けて呼ぶ。トレース中は記録の分だけ遅くなるので、画像の ms は「トレース時」と注記し、**api-latency の統計とは比べない**（同じ API の通常の数字は api-latency の画像を見る）。
- 冪等キー（`X-Unique-Request-Identifier`）は api-latency と同じく毎回新しい UUID。状態が変わる API の前提は、既存シナリオの `before`。

## 10. テスト

| 対象 | 内容 |
| --- | --- |
| サーバー（PHPUnit。Feature） | (1) ヘッダー無しではトレース ID が付かず、リスナーが付かない。(2) ヘッダーありで ID が付き、保存した JSON に SQL・Redis・master_cache・4 区間が入る。(3) **機密が出ない**: ① 実キーで正規化を確かめる: `signup_rate_limit:device:SECRET-DEVICE`・`signup_rate_limit:ip:203.0.113.9`・`client_nonce:SECRET-NONCE`・`idempotency:123:<uuid>:api/x/y`・`unknown_key:SECRET` を Cache に書き、保存 JSON に `SECRET`・IP・nonce・端末 ID が含まれないこと（許可リスト外は `unknown_key:…`）。② バインド値に `secret-xyz` を使った SQL、`DB::raw('c + '.$delta)` や文字列直書きの SQL → 保存 JSON の SQL に値・リテラルが無い。③ 値の入った SET・`Authorization`・`X-Unique-Request-Identifier` が JSON に無い。(4) 登録処理（クラスメソッド）に `production` を渡すとルート・リスナーが登録されず、`local`/`testing` では登録される。`app()->environment()` を書き換えて登録し直す方式にはしない。(5) キーの形の正規化（`mst:` の版 DB 名 → `{db}`、`player_request:{id}` など）。(6) 呼び出し元が絶対パスでない（`app/` 側と `packages/` 側のフレームの両方。後者は repo ルート相対）。(5)(6) と 4.1「束ね方」の規則（Cache イベントと Redis コマンドの二重計上が 1 行になる・`start_ms` の逆算・prefix の突き合わせ・`LARAVEL_START` 未定義のフォールバック・既存接続への `setEventDispatcher`）は、**実装 PR の最初のテストで固定**する(7) 256 KB の上限で `truncated` |
| オーバーヘッド | (8) ヘッダー無しのリクエストで、`DB::getEventDispatcher()` のリスナー数が増えていないこと（件数で固定。時間は測らない＝不安定）。トレース有効時の増分（`debug_backtrace` 含む）は実装後に 50 回で測って 9 節の注記に書く（必須） |
| スキル（unittest。`scripts/tests`。既存と同書式） | 同じ呼び出しの束ね（×N）・上位 30 件＋残り・代表の選び方（中央値の回）・SVG が妥当な XML（`xml.dom.minidom`。既存 `SvgTest` と同じ）・日本語・`<` `&` のエスケープ・JSON スキーマの検証（未知のキーを落とす）・PR 本文のマーカー置換（`trace` のマーカーで二重にならない）・api-latency の import の確認 |
| 既存 | api-latency の既存テストが変わらず通ること（`python3 -m unittest discover -s .claude/skills/api-latency/scripts/tests`）。`make check`（pint・PHPStan・全テスト）を通す |

### 10.1 テスト（4.4・4.5・6.1 の追加分）

| 対象 | 内容 |
| --- | --- |
| スキル（A。PR 3a） | 隙間の計算: 昇順・`cursor`（**重なる呼び出しの実効 ms**・入れ子で二重に数えない）・**`response` 区間でのクリップ（`boot` 内の呼び出し・境目をまたぐ呼び出し・`cursor` 初期値 `R0`）**・先頭の隙間・**基底フレーム（`_Base*`・`packages/`）を飛ばした帰属（`master_cache` の `stack[0]`）**・最後の呼び出しの後は別枠・**`truncated: true` のときは別枠にせず警告**・0.05 ms 未満は微小・`caller` null は「呼び出し元不明」・`mget` の `ms: 0` の行・`stack` への積み上げ。**恒等式**（4.4。許容誤差 ±0.01 ms × 項数）が `sample-trace.json` と、重なる呼び出し・`response` 外の呼び出しを足した JSON で成り立つ。SVG が妥当な XML・「PHP」の帯と「処理（呼び出しの間）」の行が出る |
| サーバー（B。PR 4） | (1) ヘッダー無し・本番相当（登録メソッドに `production`）では `SpanProbe` のハンドラが `null` のまま、JSON は schema 1。(2) 入れ子の `parent`・`id`・`calls[].span`。(3) 包んだ処理が例外を投げても区間が閉じて、例外がそのまま出る・ハンドラの失敗でリクエストが壊れない。(4) **ラベルの正規化**: 無名クラス・closure・`/Users/…` を含む・値（`foo:123`）を含む・`throttle:60,1` を含むラベルが保存 JSON に出ない。JSON に `file`・`caller` が区間に無い。(5) 0.05 ms 未満の葉の捨て。(6) 256 KB を超えたときの落とす順（葉の区間 → 呼び出し → 葉だけの区間）と `spans_truncated`。(7) `Debug\LatencyTrace` を `app/Debug` の外から参照しない（既存 (2)）と、本番のコードは `SpanProbe` だけを参照するアーキテクチャテスト。**`SpanProbe` の追加で `LatencyTraceIsolationTest`・`PackageIndependenceTest` が変更なしで通る**（`SpanProbe` は `App\` を参照しない）。(8) 区間を足した `_BaseController`・`UseCaseTrait` で既存のテストが変わらず通る。(9) オーバーヘッドを 50 回で測る（必須）。(10) **`hrtime` と `microtime` の一致**: 同じ処理を SQL で挟み、区間の `[start, end]` に呼び出しが入ること（±0.01 ms）。(11) 葉の区間を落とすと `calls[].span` が親に付け替わる・`calls` が空でも 256 KB を超えるときの終了。(12) 閉じていない区間（例外・`exit` 相当）が `finish()` で閉じて `truncated: true`。(13) ヘッダー無しのリクエストの先頭で、前のハンドラが `null` に戻る。`tearDown` の reset |
| 追加（tx の別枠・時計・ラベル） | サーバー: `begin()` が microtime と hrtime を連続して取る（間に uuid 生成が入らない）・呼び出しの end 時刻が backtrace の前（SQL・Redis）・tx の印が区間内に収まる。スキル: BEGIN/COMMIT の別枠の計算（呼び出しを除く・上限・終点ちょうどの印は区間内）と、begin だけ・commit が先・rollback では別枠を作らないこと、区間の外の印は捨てること、恒等式、要注意・順位が別枠を除いた値であること、tx のラベルが重ならない（幅を求めて検査。ランダムな並びも）・線は残る。schema 1 の SVG の SHA-256 は変えない |
| スキル（B。PR 5） | schema 1 と 2 の両方を読む・**旧: `schema != 1` を拒否していたテストを「2 を読む・未知の新しい値は `spans` を無視して警告」に変える**・未知のキーを落とす。self・php_self の計算と**恒等式**（4.5.4）。入れ子の行（インデント・深さ 6 の丸め）・上位 30 件でも親が残る・`×N`。「遅い区間」の順位（php_self 降順）と要注意の目印・比率。`sample-trace-spans.json` の SVG が妥当な XML |

## 11. 実装の段取り（PR の分け方）

| PR | 内容 | 状態・前提 |
| --- | --- | --- |
| 0 | 初版の設計 md | マージ済み |
| 1（#111） | サーバー: `api/app/Debug/LatencyTrace/`（記録・保存・取得ルート）＋テスト。JSON スキーマ（6 節）を README に固定 | **マージ済み** |
| 2（#112） | api-latency の後方互換の変更（8 節の 1〜4）＋テスト | **マージ済み** |
| 3（#113） | スキル: `.claude/skills/api-trace/`（trace.py・画像・PR への貼り付け・SKILL.md ほか） | **マージ済み** |

境界は JSON スキーマ（PR 1〜3 は上のとおり済み）。

**PR の追加（4.4・4.5 の追記分。PR 0〜3 は上のとおり済み）**:

| PR | 内容 | 前提 |
| --- | --- | --- |
| 3a（A） | スキル: 4.4（隙間の帰属）・7.1 の A を `tracelib/` に新規で足す（`tracelib/` に隙間の計算はまだ無い）。**サーバー・スキーマ・`model.py` の変更なし**（schema 1 のまま） | PR 3 のマージ済み |
| 3b（**必須**） | スキル: `model.py` が schema 1 と 2 の両方を読み（`SCHEMA` を読める集合 `{1, 2}` に）、知らない新しい値は `spans` を無視して警告（6.1）。旧「`schema != 1` を拒否」のテストを直す。**PR 4 より前にマージする**（PR 4 のあとはヘッダー有りの全トレースが schema 2 になり、現行の `model.py` は拒否するため） | 3a と並行可 |
| 4 | サーバー: `packages/nexus-core` の `SpanProbe`（4.5.2）・`_BaseController::execute()`・`UseCaseTrait::executeWithTransaction()`・`_BaseMstRepository`/`_BaseSysRepository` の共通の入口に区間を足す。`TraceStore` に spans を落とす処理を新規で足す（6.1）。**実装の注意**: `LatencyTraceIsolationTest` は `packages/` も走査し、`App\Debug`・`Debug\LatencyTrace` の文字列を**コメントにも書かせない**ので、`SpanProbe` のコメント・docblock にもこの文字列を書かない。ハンドラの型は `?Closure`（またはインターフェース。PHPStan level 8 で `@var`・`@param Closure(string): mixed` と `run` の戻りの `@template T` / `@param Closure(): T` / `@return T` を付ける）。schema 2（6.1）を README・`sample-trace-spans.json` に**ここで固定**。オーバーヘッドの測定 | **3b のマージ**（必須）・人の確認（Q13・Q14） |
| 4b（任意） | ルートのミドルウェアの差し替え（`TracedMiddleware`。4.5.1）。ルート・`terminate` に触るので **PR 4 の仕様から切り離し**、`kind: middleware` は 4b まで出ない（6.1） | 4 のマージ・Q13 の承認 |
| 5 | スキル: 入れ子のタイムライン・「遅い区間」の表・比率（7.1 の B） | **実装済み**（`tracelib/spans.py`・`svg_trace.py`。閾値・分母は仮置きのまま実機で調整する） |

## 12. 確認事項（人が決める点）

| # | 問い | 仮置き | 理由 | 別案 |
| --- | --- | --- | --- | --- |
| Q1 | api-latency を拡張せず別スキル `api-trace` にする。名前は | `api-trace` | 人の追加指示。責務が違い、発動語を分けられる | `api-flow`、`api-profile` |
| Q2 | オプトインのヘッダー名 | `X-Latency-Trace: 1`、応答 `X-Latency-Trace-Id` | api-latency の名前と揃う | `X-Trace` |
| Q3 | 置き場と取得ルート | `api/app/Debug/LatencyTrace/`、`POST /api/debug/latency-trace/get`（local/testing のみ・認証なし） | packages は `App\` 参照不可。ルートは本番に登録しない | packages に置く（api 依存を Contract で逆転）。認証つきにする（ログインした本人のトレースだけ） |
| Q4 | 取り出し方 | ID ヘッダー＋Redis に 120 秒保存 | nginx のヘッダーバッファ（設定無し）を超えうる | gzip+base64 のヘッダー（打ち切りあり） |
| Q5 | Redis の「外れ」 | Cache の `CacheMissed` があるものだけ。生コマンドの外れは出さない | 戻り値を見られない | 生コマンドの戻り値を見るラッパー（侵襲が大きい） |
| Q6 | ミドルウェア・UseCase の区間、行ロックの待ち（**追記: 区間は Q13 で更新**。行ロックの待ちは v1 のまま取らない） | v1 では取らない。トランザクションの境目だけ印 | フックが無い／既存コードに手を入れる | `_BaseController::execute()` に区間を足す |
| Q7 | 回数と代表 | ウォームアップ 1＋計測 3、`total_ms` の中央値の回 | イメージが 3 回の平均 | 5 回・最も遅い回 |
| Q8 | 部品の共有 | A（import）。api-latency に後方互換の追加 4 点 | 安全装置を 1 か所に | B（共通 lib）、C（コピー） |
| Q9 | トレースする API の選び方 | シナリオは共有。`--only` と `--from-result` で選ぶ | api-latency の検証が未知キーを拒否する。書式を変えない | シナリオに `trace` キーを足す（api-latency の検証と docs を直す） |
| Q10 | SQL の行数の集計カード | 出さない | `QueryExecuted` に行数が無い | PDO のラッパーで取る（侵襲が大きい） |
| Q11 | 判定の線（警告 200 ms・遅い 500 ms）を画像に重ねる | `--from-result` のときだけ（api-latency の既定値のまま） | トレース時は遅くなるので数字の意味が違う | 重ねない |
| Q12 | 隙間の帰属の規則（4.4） | 次の呼び出しの帰属先（基底フレームを飛ばした業務フレーム）に帰属（推定）。最後の呼び出しの後は別枠「応答作成」（`truncated` のときは警告）。0.05 ms 未満は微小。スキル側だけで出す。**0.05 ms は実測の根拠が無い仮置き。実機で見て調整する** | サーバーの変更が要らない。無理に寄せると誤る | 最後の呼び出しの後を最後の呼び出し元へ帰属。閾値を変える |
| Q13 | 区間（span）をサーバーに足すか。ミドルウェアも包むか（Q6 を更新） | 足す（opt-in・local/testing のヘッダー有りだけ）。UseCase・Controller・transaction・共通のリポジトリの入口は PR 4、ミドルウェアは PR 4b（任意） | 既存コードへの変更が小さい `SpanProbe` で足せる。ミドルウェアはルートの差し替えで侵襲が大きい | ミドルウェアは取らない（隙間の帰属で足りるか使ってから決める）。区間を全く足さない（A だけ） |
| Q14 | 区間を入れる対象の範囲 | `_BaseController::execute()`（controller・usecase）・`executeWithTransaction()`・`_BaseMstRepository`/`_BaseSysRepository` の共通の入口（packages の `SpanProbe` を使う）。Service・個別のリポジトリは、遅いと分かった所に人が `SpanProbe::run` を足す。**`usecase` 区間は、`execute()` の 64 か所のうち 51 か所（`$useCase->handle` 44・`use ($useCase …)` 7）で取れ、残り 13 か所（`$this->xxxUseCase` 7・`use ($request)` 5・`match` 1）は `controller` 区間だけ**（`getClosureThis` は見ない）。13 か所を取りたければ、その Controller の書き方を `$useCase` 変数に揃える | 共通の入口だけで既存コードの変更が小さい | 全 Service・全リポジトリに足す（変更が大きい）。足さない。13 か所を `getClosureThis`（Controller のみ許す）で拾う |
| Q15 | PHP 全体の分母 | `response` 区間の PHP 時間（`boot`・`routing`・`terminate` は別に出す）。**`boot` が支配的な API（キャッシュが冷えた 1 回目など）では、`response` の比率だけを見ても全体の印象と合わないので、カードの `boot` と並べて出し、結論が変わらないかを実機で見て調整する** | ユーザーが直せるのはリクエスト処理のロジック | boot・terminate も含める |
| Q16 | 「要注意」の目印の閾値 | php_self が 1 ms 以上かつ PHP 全体の 5% 以上。**実測の根拠が無い仮置き。実機で見て調整する** | 目印であり判定ではない。api-latency の判定とは別 | 閾値を変える・目印を出さない |
| Q17 | 区間の件数上限と、将来のサンプリング | 2000 件。Excimer 等のサンプリングは今回の対象外（将来案） | `calls` の 5000 と別に持つ。サイズは 256 KB 内で落とす順を決めてある | 上限を変える。サンプリングを別の設計にする |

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
- 実機の結果（トレース 2026-12-07。transaction 区間の php_self）: 要注意になった transaction 区間の php_self の中身は、主に **BEGIN フェーズ**（system と shard1〜3 の全接続の `beginTransaction()`。shard ごとの初回の BEGIN が約 1.0〜1.5 ms で、接続の確立を含むと推定。同じ接続の 2 本目の savepoint は約 0.1 ms）と COMMIT フェーズ（約 0.4〜0.55 ms）で、PHP のロジックではなかった。そこで 4.5.4 のとおり別枠にした。あわせて、区間の起点の対（microtime と hrtime）の間に処理が挟まって区間の時刻が最大約 1.1〜1.25 ms 早くずれ、最後の COMMIT の印が区間の終点より約 0.11〜0.15 ms 後に来ていたため、`begin()` で連続して取る・stamp を backtrace の前に取るよう直した（4.5.2）。直した後に 4 API（auth/login・friend/list・album/list ほか）を再トレースした結果、tx の最後の COMMIT の印は 9 回すべてで区間の終点以前（終点との差は −0.02〜0.00 ms で丸めの範囲。実装の判定〔end_ms を 2 桁に丸めて比べる〕でも 9/9）に収まった（修正前の 9 回は +0.10〜+0.15 ms が 8 回、+1.25 ms が 1 回）。そこで終点の 0.3 ms の許容は外した。
- 読み取り専用 API（friend/list・album/list）は `executeReadOnly` へ移行すると、transaction 区間（と BEGIN/COMMIT の別枠）が出なくなる（上の BEGIN フェーズの時間を省ける）。
- 安全装置（PR 1 で追加）: 記録の失敗（リスナー・開始・保存）は握りつぶし、ヘッダー付きのリクエストを 500 にしない。`calls`・`tx` は 5000 件で打ち切り `truncated: true`。
- 未確認: `.opencode` の扱い（PR 3）。
