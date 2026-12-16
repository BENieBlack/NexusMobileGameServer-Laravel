# 運営ツール（tool/）

運営ツールの画面・DB・マスターデータのデプロイに手を入れるときに読む。
コンテナ・テストの回し方は [development.md](./development.md)、マスターデータがクライアントに届くまでの流れは [api.md](./api.md)。

## 構成

- `tool/` は api とは別の Laravel アプリで、composer の依存も別。api のクラスや packages の Repository は使わず、`DB::connection()` で各DBを直接読み書きする
- URL は http://localhost:8091（tool-web / tool-php）。ルートは `tool/routes/web.php` だけ
- 画面は Inertia + Vue（`resources/js/Pages/`）と Blade（`resources/views/`。管理者管理とプレイヤー画面）が混在している
- `app/Console/Commands/` に `master:*` コマンドがある（下の「マスターデータの build・import・切り替え」）
- ログインはセッション認証で、ユーザーモデルは `App\Models\Admin\AdmAccount`（`config/auth.php`）。`AdminAccountSeeder` が初期の管理者を作る。ローカル・テスト（`APP_ENV` が `local`・`testing`）は、環境変数が無ければ `admin@example.com` / `admin`。**それ以外の環境は、`ADMIN_INITIAL_EMAIL` と `ADMIN_INITIAL_PASSWORD` が必須**で、無い・既知の既定値・12 文字未満なら何も作らずに失敗する。既に同じメールアドレスのアカウントがあれば何もしない（流し直してもパスワードは戻らない）
- ログインは総当たり対策で、失敗した試行を IP とメールアドレス（ハッシュにして保存）の 2 軸で数える（`App\Support\LoginThrottle`）。上限は IP 20 回・メールアドレス 10 回・窓 15 分（`config/auth.php` の `login_throttle`。環境変数 `LOGIN_THROTTLE_MAX_PER_IP`・`LOGIN_THROTTLE_MAX_PER_EMAIL`・`LOGIN_THROTTLE_DECAY_SECONDS`）。どちらかに達すると、正しいパスワードでもログインできず、フォームのエラー（メールアドレス欄）で待ち秒数を返す。成功するとそのメールアドレスの失敗回数が戻る。キャッシュ（`CACHE_STORE`）に載るので、Redis が止まるとログインが 500 になりうる

## DB 接続

`tool/config/database.php`。

| 接続名 | ホスト | 用途 |
|---|---|---|
| `admin` | db-core（`-admin`） | `adm_*`。既定の接続 |
| `tool` | db-core（`-tool`） | `tol_*` |
| `system` | db-core（`-system`） | `sys_player` の参照、`sys_deploy*` への登録・切り替え、`MasterDeployLock`（`GET_LOCK`） |
| `master` | db-core（`-master`） | **基底 DB**（`{APP_NAME}-{APP_ENV}-master`。版の DB の雛形）。版の DB（`{基底}-{deploy_key}-{hash16}`）・作業用 DB は、この接続のサーバー上に作る |
| `shard1`〜`shardN`（N は `DB_SHARD_COUNT`。既定 2） | db-shard1〜N | プレイヤーのログ参照、ダッシュボードの集計 |

- 既定接続は `TOOL_DB_CONNECTION`（既定 `admin`）。共有の `.env` にある `DB_CONNECTION=sqlite` は読まない
- Eloquent モデルは `app/Models/Admin/` の4つ（AdmAccount, AdmRole, AdmPage, AdmPermission）だけ。tool と他DBは `DB::connection()` で扱う

## マイグレーション

- `tool/database/migrations/admin/` と `tool/`。`Schema::connection('admin')` / `Schema::connection('tool')` で接続を固定する
- `make migrate` には含まれない。次で流す

```bash
docker compose exec -T tool-php php artisan migrate --path=database/migrations/admin --database=admin --force
docker compose exec -T tool-php php artisan migrate --path=database/migrations/tool --database=tool --force
```

| DB | テーブル |
|---|---|
| admin | `adm_account`, `adm_role`, `adm_page`, `adm_permission`, `adm_account_role`, `sessions`, Laravel 標準（cache, cache_locks, jobs, job_batches, failed_jobs） |
| tool | `tol_master_status`, `tol_asset_status`, `tol_banner`, `tol_cache_control`, `tol_maintenance`, `tol_notice`, `tol_dashboard_retention`, `tol_dashboard_access_cache`, Laravel 標準 |

コードから使っている `tol_*` は `tol_dashboard_retention` と `tol_dashboard_access_cache` だけ。他の `tol_*` はテーブルだけあり、画面も処理も無い。

## 主な機能

### マスターデータの build・import・切り替え（`/master-import`）

版ごとの master DB 設計（ADR 0007）。設計の正本は `docs/design/master-distribution/`（`api.md` が HTTP・CLI・エラー表、`db.md` が DB・成果物・登録）。`MasterImportController` は薄い層で、操作は次のクラスが行う（`app/Services/`）。

| 操作 | クラス | 環境（`MASTER_DEPLOY_ROLE`） |
| --- | --- | --- |
| build（シート → 成果物と版の DB → system に登録） | `MasterBuildRunner` | build（develop・LD・QA） |
| import（上流の成果物 → 版の DB → system に登録） | `MasterImportRunner` | import（review・production・staging） |
| finalize（追従検出 → `final.json`） | `MasterFinalizeRunner` | build |
| rollback・cancel-schedule・cleanup・deactivate / activate・resolve-unknown | `MasterRollbackService`・`MasterCancelScheduleService`・`MasterCleanupService`・`MasterActivationService`・`MasterResolveUnknownService`（共通部分は `MasterDeployOperation`、1 回の実行の状態は `MasterDeployRun`。実行記録は `MasterRunRecord`、start_at の検査は `MasterStartAtResolver` を使う） | どちらも可 |
| target・artifact-list（読み取りだけ） | `MasterDeployTargetService` | どちらも可 |
| 版の DB・作業用 DB・基底 DB の命名と設定の検査、識別子の引用 `quote`、hash の長さ `HASH_LENGTH`（DB に触れない。命名は `MasterVersionDatabase` の `naming` で公開。`quote`・`HASH_LENGTH` は各所が直接使う） | `MasterDatabaseNaming` | build・import |
| 追従検出の row_digest の計算（現在のシートを T で畳み直す。作業用 DB を作って捨てる。`MasterBuildRunner::computeRowDigest` が委譲し、finalize の既定の `digestProvider` もこれを使う） | `MasterRowDigester` | build |
| シート・マスター定義の読み込み・検証・畳み（build の read → validate → fold と追従検出が共有。実行記録には触れない。`MasterBuildRunner`・`MasterRowDigester` が使う） | `MasterSheetReader` | build |
| 版の DB・基底 DB のスキーマ検査（`mst_%` の表の一覧・構造・スキーマ版と、行の並び＝主キー昇順の `ORDER BY`（複合主キーは PRIMARY インデックスの列順で、表の列順ではない。`primaryKeyOrderBy`）。`MasterRowStore` の行の書き出しと `MasterDataExporter` の配信 SQLite はこの並びを共有する。接続は呼び出し側が渡す。`MasterVersionDatabase` の `inspector` で公開し、api 側 `MstSchemaFingerprint` と同じ算出） | `MasterSchemaInspector` | build・import |
| 版の DB の行の入出力（畳み後の採用行・成果物の NDJSON の投入、DB 間の行のコピー、NDJSON の書き出し、往復検査、読み取り専用の接続。接続は呼び出し側が渡す。`MasterVersionDatabase` の `rows` で公開。`READ_CONNECTION`・`AUTO_COLUMNS`・`FIXED_TIMESTAMP` はここの定数） | `MasterRowStore` | build・import |
| 利用者に出してよい例外の文言 `safeMessage`（状態を持たない static。QueryException の SQL・バインド値を出さない） | `MasterErrorMessage` | build・import |
| 1 回の実行の状態と失敗時の DROP（実行記録の id・summary・この run が作った DB 名・`keepDatabases`・作業ディレクトリ。呼び出しごとに新しく作る `final` クラス。`MasterDeployOperation` が `$run` として持ち、`runLocked` が create の後に差し替える。ロックなしの経路は `resetState` の id なしの run） | `MasterDeployRun` | build・import・finalize・rollback・activate・cancel・cleanup |
| 実行記録（`tol_master_deploy_run`）の作成・更新・summary の符号化・復号・時刻の文字列化（状態を持たない。`runId`・`summary`・`created` は `MasterDeployRun` が持ち、引数で渡す。各操作が `runRecord` として使う。排他・実行記録の流れ `runLocked` と失敗の後始末 `failRun` は `MasterDeployOperation` にあり、build も同じものを使う。失敗時の DROP は、sys の COMMIT の成否が不明なら版の DB を残し、作業用 DB は常に捨てる） | `MasterRunRecord` | build・import |
| 明示された start_at の検査（過去・近すぎ・形式。状態を持たない。`MasterDeployOperation` が `startAtResolver` として持ち、build・import が使う） | `MasterStartAtResolver` | build・import |
| 成果物の配置（同じ `{deploy_key}_{hash16}` に完成した成果物があれば hash を比べて再利用、違えば `artifact_dir_collision`、置けなければ `store_failed`。manifest の `group_list` から表の一覧 `tableMap` を作る。状態を持たない。build・import が `placer` として持つ） | `MasterArtifactPlacer` | build・import |
| 版の DB の採否・作成（既存の master が使えるかの判定 `isUsable`、同名 DB の採用・collision、作成と往復検査。投入元は Closure で渡す: import 系は NDJSON、build は作業用 DB からのコピー。状態を持たない。`MasterDeployOperation` が `provisioner` として持ち、`MasterVersionRestorer`・build の `ensureVersionDatabase` が使う） | `MasterVersionDatabaseProvisioner` | build・import |
| 版の復元（既存の DB が使えるかを確かめ、使えなければ成果物から版の DB を作り直す。rollback・activate は `ensureUsable`〔包み直さず、例外コードは引数〕、import の I5 は `isUsable`・`verifyArtifact`・`createVersionDatabase` を使う。`manifestTables` もここ。状態を持たない: phase・一時ディレクトリ・作る直前の記録 `beginCreate` は Closure で受け、sys の更新と `created` の整理〔forgetCreated・dropCreated〕・例外の包み直しは呼び出し側に残る。`MasterDeployOperation` が `restorer` として持つ） | `MasterVersionRestorer` | rollback・activate・import |
| sys への登録と schedule キャッシュの破棄（`register`: 登録・COMMIT 不明の読み直し、`forgetSchedule`・`cacheWarning`。状態を持たない。COMMIT 不明の経路に入ったことは結果の `unknown` と `onUnknown` で返し、`keepDatabases` は呼び出し側が立てる。`MasterDeployOperation` が `sysRegistrar` として持つ。`stale_cache_possible` は activate 固有で、ここには置かない） | `MasterSysRegistrar` | build・import・rollback・activate・cancel・resolve-unknown |

- 順序と排他: 環境設定の検査（role・T・本番ガード）→ `GET_LOCK`（待たない。取れなければ `deploy_locked`）→ 実行記録 `tol_master_deploy_run` → 本処理。登録は system の 1 トランザクション。失敗したときはその run が新規に作った DB だけ `DROP` する（build も `runLocked` の流れ）。`dry_run` は実行記録を書かない（import の dry_run だけロックを取る）
- T（畳みの上限）はリクエストにも CLI にも渡さない。`MASTER_DEPLOY_FIXED_KEY`（予約キー）か `MASTER_DEPLOY_KEY`（本物の形）のどちらか 1 つで決める
- 切り替えは `sys_deploy.start_at`（UTC）。ゲーム API は `start_at` 基準で版の DB に切り替わる。`is_active` を落とすのは `deactivate`（緊急停止）だけ
- 成果物は `master_artifact` disk（ローカルは `tool/public/masterdata/{deploy_key}_{hash16}/`、git に入れない）。import の上流は `master_artifact_upstream` disk（`MASTER_ARTIFACT_UPSTREAM_ROOT`）。本番は `MASTER_ARTIFACT_DRIVER=s3`（上流は `MASTER_ARTIFACT_UPSTREAM_DRIVER=s3`）と専用の `MASTER_ARTIFACT_S3_*`（`MASTER_ARTIFACT_UPSTREAM_S3_*`）で S3 に切り替える（`.env.example` 参照。書き込みには長期の `Cache-Control` が付く。s3 のキーは `masterdata/{deploy_key}_{hash16}/{file}`（両ディスクに `root = masterdata`）。CDN のドメインは api の `MASTER_PUBLIC_BASE_URL`（version 応答の `master.base_url`）で返し、`public_url` は相対パスのまま。IAM は決定: IAM ロール・環境ごとの最小権限・ACL 無効のバケット。`master_artifact` の s3 は ACL を送らない独自の driver `s3_without_acl`〔`App\Support\S3WithoutAclDisk`〕。api.md 15.2）
- 時間のかかる HTTP（build・import など）は nginx の既定 60 秒を超えると 504 になるが、処理は `ignore_user_abort` で最後まで続く。結果は `target` の `last_run`（と実行記録）で見る
- キャッシュ: 操作の後に `sys:sys_deploy:schedule` だけを `forget` する（`MasterCacheInvalidator`）。master のキャッシュは版つきキーなので破棄しない。失敗しても操作は成功のまま警告 `schedule_cache_not_invalidated`（`clear-cache` で再試行）
- `MasterCacheInvalidator`・`MasterArtifactPlacer`・`MasterSysRegistrar`・`MasterVersionDatabaseProvisioner`・`MasterVersionRestorer` と各 Runner はコンテナに明示的に登録してある（`AppServiceProvider` の bind）。自動解決に任せると、キャッシュストアが既定のものになる

#### HTTP

| ルート | 内容 |
| --- | --- |
| `GET /master-import`（`master.view`） | 画面（Inertia。props に `target`）。画面（`Index.vue`。部品は `resources/js/Components/MasterImport/`）は `target.role` で切り替える。build は検証（dry run）・build・QA 完了（検証 → 確定）とシート一覧（読まれるタブの確認用）、import は上流の成果物の選択と `start_at`（UTC 入力・JST 併記・「すぐ」）での dry run・取り込み。共通で、対象（env・T・基底 DB・いまの版・直近の run・warning）、予約の取り消し・止める・再開、版の一覧と「この版に戻す」、掃除（dry run → 確認 → 実行）、結果表示（表ごとの件数・`error_list` 20 件・警告・棚卸し）を持つ。504 でも処理は続くので、応答が切れたら `target` を自動で再取得して run を追う |
| `GET /master-import/target`・`/artifact-list?source=upstream\|own`（`master.view`） | 対象・版の一覧・予約・警告 / 成果物の一覧 |
| `POST /master-import/build`・`/finalize`（`master.build`）、`/import`（`master.import`）、`/rollback`（`master.switch`） | `dry_run` 可。import は `start_at` のキーが必須（値は null 可） |
| `POST /master-import/cancel-schedule`・`/deactivate`・`/activate`（`master.switch`） | `sys_deploy_id` |
| `POST /master-import/cleanup`（`master.maintenance`） | 既定は `dry_run`（`dry_run=false` で実行） |
| `POST /master-import/clear-cache`（import・switch・maintenance のいずれか）・`/resolve-unknown`（`master.maintenance`） | schedule キー（と `id`・`deploy_key`・`tables`・旧キー）の破棄 / `register_unknown` の片付け（`run_id`） |
| `GET /master-import/all-sheets`・`/spreadsheets`・`/sheets`・`/preview`（`master.view`） | シートの一覧・内容の確認。build の環境だけ（import の環境は `role_forbidden`） |

- 失敗は `{status: error, code, message, error_list, run_id}` を、`api.md` 13.1 の HTTP ステータスで返す（`MasterDeployRunException`）。入力の形式の誤りは Laravel 標準の 422。入力は `app/Http/Requests/MasterImport/`
- `POST /master-import/deploy`・`execute`・`export` は廃止（404）

#### CLI（`php artisan`。tool-php コンテナで実行）

`master:build [--dry-run] [--start-at=]`・`master:import {artifact_dir} --start-at= [--dry-run]`（`--start-at=now` で「すぐ」）・`master:finalize {artifact_dir} [--dry-run] [--allow-unverified]`・`master:verify-sheet {artifact_dir}`・`master:rollback {sys_deploy_master_id} [--dry-run]`・`master:cancel-schedule {sys_deploy_id}`・`master:deactivate {sys_deploy_id}`・`master:activate {sys_deploy_id}`・`master:resolve-unknown {run_id}`・`master:cleanup [--execute]`（付けないと dry run）。

- 終了コード: 0 成功（警告つきを含む）/ 1 実行中の失敗・想定外 / 2 入力・検証の失敗 / 3 排他 / 4 環境・状態の前提で拒否（対応表は `App\Support\MasterDeployFailure::exitCode`）
- 出力は結果の表と `error_list` を標準出力に。日時は UTC に JST を併記する。`adm_account_id` は null で記録される
- `mst:migrate-versions`（api 側。版の DB 全部にマイグレーションを流して `schema_fingerprint` を更新する）は凍結後に使う。tool の build・import と同じ `MasterDeployLock` の名前のロックを取る。指紋の算出とロック名は tool と同じで、`packages/nexus-core/src/MasterDeploy/` と tool の `MasterSchemaInspector`・`MasterDeployLock` が互いのコメントで参照し、一致は tool の `MstSchemaFingerprintParityTest`・`MasterDeployLockNameParityTest` が確かめる

#### テスト

master を使うテストは実 MySQL（db-core）に、テストごとの使い捨て `APP_NAME`（`nxt` + 乱数）の基底 DB・版の DB を作り、終了時に接頭辞で全部消す（`tests/Feature/MasterVersionedTestCase.php`）。system・tool は SQLite のメモリ、ロックと schedule キャッシュはモック。

### ダッシュボード（`/dashboard`）

- 売上は `shard1` 接続（シャード1）から集計する
- アクセス数と継続率は `tol_dashboard_access_cache` / `tol_dashboard_retention` にキャッシュし、無ければジョブ（`CalculateAccessCacheJob`, `CalculateRetentionJob`）を database キューに積む。キューワーカーのコンテナは無いので、ローカルで集計させるには tool-php で `php artisan queue:work` を動かす

### プレイヤー（`/player/list`, `/player/index`, `/player/log`）

- `list`: `sys_player` を `my_id` / `uuid` の部分一致で検索（最大50件）
- `index`: `sys_player` の基本情報だけを表示する
- `log`: 全シャードの `log_*` テーブルからプレイヤーの履歴を最新100件ずつ表示する。表示するテーブルは `PlayerHistoryController::LOG_TABLES`

### 管理者・ロール・ページ（`/adm/*`）

`AdmManagementController`。アカウント、ロール、ページの一覧・作成・編集。

### ツールに無いもの

メンテナンスの開始・終了は tool ではなく API の `POST /api/admin/maintenance/start|end`（`ADMIN_TOKEN` で認証）。お知らせ・バナーの画面は無い。

## 権限

担当者のロールに、画面（ページ）単位の許可を付ける。設計の正本は `docs/design/tool-role-permission/design.md`。

### 構造

- `adm_role`（ID は文字列）と `adm_page`（ID は文字列）を `adm_permission` で結ぶ。`adm_permission` は**許可リスト**（行がある `(ロール, ページ)` だけが許可。`AdmRole::permittedPages()`・`AdmPage::permittingRoles()`）。アカウントとロールは `adm_account_role` で多対多
- ページ ID は `App\Support\AdminPage`（enum）が正本（`dashboard`・`player.list`・`player.detail`・`player.log`・`master.view`・`master.build`・`master.import`・`master.switch`・`master.maintenance`）。`adm_page` の行は、ロールの保存時に無ければ作る（enum に無い古い行は判定に影響しない）
- 判定は `AdmAccount::canAccessPage(AdminPage|string)`。スーパー管理者（name が `admin` かつ email が `config('auth.super_admin_email')`。既定は `admin@example.com`、`ADMIN_INITIAL_EMAIL` を渡していればその値）は常に可、それ以外は所属ロールの許可の和集合に入っていれば可（enum に無い値・ロール無し・許可が空は不可）。許可済み ID はインスタンスに 1 回のクエリで保持する（`refresh()`・`forgetPermittedPages()` で捨てる）。キャッシュはせず、権限の変更は次のリクエストから効く
- 判定は ID ごとに独立で、書き込みの ID は `master.view` を含意しない。そのためロールの保存時に、同じロールの中で依存を検証する（`AdminPage::requires()`。`master.build`・`master.import`・`master.switch`・`master.maintenance` は `master.view` が、`player.detail`・`player.log` は `player.list` が要る。足りなければ検証エラーで、自動では足さない）

### ルートへの適用

- 全ルートに、次のどれかが付く（`RouteAuthorizationCoverageTest` が `Route::getRoutes()` の全ルートで固定する。新しいルートを足して付け忘れると落ちる）
  - `page.access:<ページ ID>`（`App\Http\Middleware\EnsurePageAccess`）: 指定した ID の**いずれか 1 つ**を許可されたアカウントだけを通す。それ以外は 403（本文は「このページを開く権限がありません。」。警告ログにはアカウント ID・メソッド・パス・要求されたページ ID だけを残し、本文・クエリ・メールアドレスは残さない）。ルートモデルバインディングより前に判定する（存在しない ID でも 404 でなく 403）
  - `super.admin`（`App\Http\Middleware\EnsureSuperAdmin`）: アカウント・ロール・ページの管理（`adm/*` の 15 ルート）。担当者には、どんな許可があっても開けない（権限を変える権限を渡さないため）
  - 認証（`auth`）だけ: `POST /logout`（権限が無くてもログアウトできる）と `GET /`
  - ゲスト: `GET・POST /login`。ほかに `GET /up`（ヘルスチェック）
- ページ ID とルートの対応

| ルート | ページ ID |
| --- | --- |
| `GET /dashboard`・`/dashboard/access-status`・`/dashboard/retention-status` | `dashboard` |
| `GET /player/list` / `/player/index` / `/player/log` | `player.list` / `player.detail` / `player.log` |
| `GET /master-import` と、画面が読む GET（`target`・`artifact-list`・`all-sheets`・`spreadsheets`・`sheets`・`preview`） | `master.view` |
| `POST /master-import/build`・`/finalize` | `master.build` |
| `POST /master-import/import` | `master.import` |
| `POST /master-import/rollback`・`/cancel-schedule`・`/deactivate`・`/activate` | `master.switch` |
| `POST /master-import/cleanup`・`/resolve-unknown` | `master.maintenance` |
| `POST /master-import/clear-cache` | `master.import`・`master.switch`・`master.maintenance` のいずれか |

- `dry_run` も本実行と同じルートなので、同じページ ID が要る
- `GET /` は、許可された最初のページ（`AdminPage::menuOrder()` 順。画面になるのは `dashboard`・`master.view`・`player.list`）へ redirect する（`HomeRedirectController`）。1 つも許可が無ければ 403 で、`errors/403.blade.php`（「権限がありません。管理者に連絡してください。」とログアウトのフォーム）を出す。ログイン後の行き先は `intended('/')`（ログイン前に開こうとしたページがあればそこへ戻る）
- `local` ディスクの `serve` は `false`（認証なしの `storage.local` ルートを作らない）

### 画面の出し分け

- `HandleInertiaRequests` が `auth.permitted_pages`（許可された ID。スーパー管理者は全 ID）・`auth.is_super_admin` を共有する
- `DashboardLayout.vue`: 側面メニューの `/master-import` は `master.view`、ヘッダーのロゴの `/dashboard` リンクは `dashboard` のときだけ。`adm/*`（アカウント・ロール・ページ）への導線は、スーパー管理者にだけ側面メニューに出す
- `MasterImport/Index.vue`: build・finalize は `master.build`、import は `master.import`、rollback・cancel-schedule・deactivate・activate は `master.switch`、cleanup・resolve-unknown は `master.maintenance`、clear-cache は import・switch・maintenance のいずれか、のときだけボタンを出す（`ResultPanel.vue` の clear-cache の再試行ボタンも同じ）
- Blade: プレイヤー一覧の行のリンクは `player.detail`、詳細の履歴タブは `player.log` のときだけ出す（`$account->canAccessPage()`）
- **判定の正はサーバー側**。画面の非表示は見た目だけで、押せば 403 になる。Vue の描画はテストが無い（ビルド・描画の仕組みが無い）ので、共有プロップの値までをテストで固定し、ボタンの出し分けは実機で確かめる。XHR（axios）の 403 は JSON の `{message}` で返り、`Index.vue` の結果パネルに文言が出る

### 設定画面と運用

- ロールの作成・編集（`adm.roles.*`）に、`AdminPage::group()` ごとのページのチェックボックスがある。保存は 1 つのトランザクション（`admin` 接続）で、`pages` を `Rule::in(AdminPage::values())` で検証（enum 外は 422）→ `requires()` の依存を検証 → 選ばれた ID の `adm_page` の行を無ければ作る → `permittedPages()->sync()`。enum に無い古い許可の行は、保存の sync で消える
- アカウントの作成・編集（`adm.accounts.*`）に、ロールのチェックボックスがある（`roles()->sync()`、`Rule::exists('admin.adm_role', 'id')`）。スーパー管理者の編集画面には欄を出さず、更新でロールが送られても付与しない。スーパー管理者の名前とメールアドレスは、画面から変えられない
- `adm.pages.index` は enum と `adm_page` の行の突き合わせ（行あり・行が無い・enum に無い古い行）を出す読み取りの画面。`createPage`・`storePage`・`editPage`・`updatePage` とルートは残すが、画面からのリンクは無く、`id` は enum の値だけ（外は 422）
- 権限の変更は `Log::info` に残す（ロールの許可: 実行したアカウント ID・ロール ID・追加・外したページ ID、アカウントのロール: 実行・対象のアカウント ID・追加・外したロール ID、パスワードの変更: 実行・対象のアカウント ID。パスワードの値・ハッシュは残さない）
- パスワードを変えたときだけ、そのアカウントの `sessions`（`SESSION_CONNECTION`、無ければ既定の接続の `session.table`。`SESSION_DRIVER=database` のときだけ効く。防御の二重化）の行を消し、`remember_token` を作り直す。さらに、認証済みルート（`routes/web.php` の `auth` グループ）に `AuthenticateSession` を付けてあり、セッションのパスワードのハッシュが DB と合わなくなったセッションはドライバに依らず無効になる（`.env.example` の既定は `file`）。自分のパスワードを変えたときは、その場でログアウトしてログイン画面へ行く。`SESSION_DRIVER` が `database` でなければ `sessions` は消さない（`AuthenticateSession` と `remember_token` の作り直しが効く）。`SESSION_CONNECTION` が `admin` 以外のときは、`sessions` の削除がトランザクションの外で走る（コミット失敗で、セッションだけ消えうる。安全側）。権限変更のログはコミット後に出す
- **`ADMIN_INITIAL_EMAIL` を後から変えない**: スーパー管理者の判定は name と email（`config('auth.super_admin_email')`）なので、既存のスーパー管理者アカウントの email と一致しなくなると、誰もスーパー管理者でなくなる（`adm/*` に誰も入れず、許可の設定ができなくなる）
- **担当者への許可を付け忘れない**: 許可が 1 つも無い担当者は、ログインしても `/` で 403 になる。付けたら、アカウント編集画面（付けたロール）とロール編集画面（そのロールの許可）の両方で確かめる
- **離任時の手順**（アカウントの削除・無効化の手段は無い）: ① ロールを全部外す（権限が無くなる）→ ② パスワードを変更する（本人が知らない値にする。保存でセッションと `remember_token` が失効する）。②を忘れるとログインはできてしまう（ただし権限は無い）
