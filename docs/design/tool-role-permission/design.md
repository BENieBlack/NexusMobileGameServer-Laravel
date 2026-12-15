# 運営ツールの認可の第 2 段（担当者のロールでページ単位に許可する）の設計

運営ツール（`tool/`）の認可の**第 2 段**の設計。第 1 段（サーバー #193。アカウント管理とマスターの書き込み系の POST 10 本をスーパー管理者だけにした）の次に、**担当者のロールに、画面（ページ）単位で許可を付ける**。1 ファイルにまとめる（DB のスキーマ変更が無く、HTTP の外部仕様も増えないため、`db.md`・`api.md` には分けない）。この文書は設計だけで、実装（コード・テスト・文書の変更）はしない。

- 前提（実装済み）: `tool/routes/web.php`・`tool/bootstrap/app.php`・`App\Http\Middleware\EnsureSuperAdmin`・`tool/app/Models/Admin/`・`tool/tests/Feature/SuperAdminGateTest.php`
- 規約: `CLAUDE.md`（呼び出し元の無い関数も削除しない。テストで固定する）、`.claude/tool.md`（「権限」の節。実装のときに更新する。13 節）
- 凡例: **決定（人）** = 人の決定（2026-12-15）。**決定** = この設計で決めたこと（理由つき。人の確認で変わりうる）。**読んだ** = コードを読んだだけで実行していない。**未確認** = 確かめていない。**人の決定が要る** = 11 節に選択肢と推奨を集めた。サーバーは main `6d1beeec`（#193）時点

## 1. 目的と範囲・やらないこと

### 1.1 決定の記録（人。2026-12-15）

| # | 決定 |
| --- | --- |
| H1 | 運営の担当ごとに権限を分けたい |
| H2 | マスターの書き込み系の操作は、担当者の**ロールだけ**に許す（スーパー管理者は常に可） |
| H3 | `adm_permission` は「そのロールに**許可**するページ」（**許可リスト**）。既定は閉じる（fail-closed） |
| H4 | 本番などの DB の `adm_permission` は**空**なので、拒否→許可の反転の移行は要らない |
| H5 | 権限は `adm_role`・`adm_permission` に設定する |

### 1.2 目的

担当者（スーパー管理者でないアカウント）に、所属するロールを通して、**ページ単位**で「入ってよい画面・実行してよい操作」を許可する。許可が無いページは、サーバーが 403 を返す。

### 1.3 やらないこと

| やらないこと | 理由 |
| --- | --- |
| ページ単位より細かい権限（行・項目・プレイヤー単位。例: 特定プレイヤーだけ見せる） | 運営の担当の分け方（H1）は「画面ごと」で足りる。行・項目の権限は、画面ごとに条件を持つことになり、判定が各コントローラーに散る。必要になった時点で別の設計にする |
| 承認フロー（申請 → 別の人が承認 → 実行） | H2 は「実行してよい人を絞る」であり、二人目の承認までは求めていない。実行の記録（8 節）は残す |
| 監査ログの画面・テーブル | 8 節のとおり、まずログ出力だけ。画面は閲覧の要件（誰が・どの頻度で見るか）が無い |
| 権限の管理（アカウント・ロール・ページの管理）を担当者に開く | 自分に権限を付けられる（権限昇格）ので、**スーパー管理者専用のまま**（3.4） |
| スーパー管理者の判定の変更（name と email での判定を、ロールや列に変える） | 本設計の目的ではない。変えると第 1 段の保護（名前・メールを画面から変えられない）の前提が崩れる。必要なら別の設計 |
| `dry_run` と本実行の権限の分離 | 同じルート・同じ操作で、リクエストの値で切り替わる（`BuildRequest` などの `dry_run`。**読んだ**）。ルートの単位で許可する本設計では分けられない（3.3・11 節 D4） |

## 2. 現状（読んだ）

- `adm_role`（`id` 文字列 64・`name`）、`adm_page`（`id` 文字列）、`adm_permission`（`adm_role_id`・`adm_page_id`。主キーは 2 列の組。**両方に外部キー**〔`cascadeOnDelete`〕）、`adm_account_role`（`adm_account_id`・`adm_role_id`。同じく外部キーあり）。`tool/database/migrations/admin/2026_01_01_000001_create_game_tables.php`
- `AdmAccount::isSuperAdmin()`（name が `admin` かつ email が `config('auth.super_admin_email')`）、`AdmAccount::canAccessPage()`（**拒否リスト**。所属ロールのどれかが拒否していれば不可。**ルートからは呼ばれていない**。`tool/tests/Feature/AdmPermissionTest.php` が固定）、`AdmRole::deniedPages()`、`AdmPage::denyingRoles()`
- `AdmManagementController` のロール・ページの画面は ID・名前しか扱わない（Blade。`resources/views/adm/`）。**ロールへのページ割り当て・アカウントへのロール付与の手段が無い**。アカウント・ロールの**削除のルートも無い**（`routes/web.php`。`index`・`create`・`store`・`edit`・`update` だけ）
- 第 1 段の `super.admin`（`EnsureSuperAdmin`）は `bootstrap/app.php` で `alias` し、`prependToPriorityList(before: SubstituteBindings::class, ...)` でルートモデルバインディングより前に置いてある。拒否は 403 と警告ログ（アカウント ID・メソッド・パス。本文は残さない）
- 画面: Inertia（`DashboardLayout.vue` の側面メニューは `/master-import` の 1 項目だけ。ヘッダーのロゴが `/dashboard`）と Blade（`adm/*`・`players/*`・`dashboard.blade.php`）が混在。`resources/` から `/adm/*` へのリンクは見つからなかった（URL を直接開く。**読んだ**）
- ログイン後の行き先は `redirect()->intended('/dashboard')`（`Auth/LoginController.php`）。`/` は `/dashboard` へのリダイレクト（`routes/web.php`）
- セッションは `SESSION_DRIVER` 既定が `database`（`config/session.php`）。`sessions` テーブルに `user_id` がある。ただし `.env.example` の `SESSION_DRIVER` の既定は `file`（実機も `file`。**確かめた**）。第 2 段で、認証済みルートに `AuthenticateSession` を足した（8.2）

## 3. ページ ID の定義

### 3.1 定義の置き場（決定）

`App\Support\AdminPage`（文字列の backed enum。`tool/app/Support/` には既に `LoginThrottle` などがある）。**コードが正本**で、`adm_page.id` はこの enum の `value` と同じ文字列にする。値は小文字のドット区切り（`master.build`）。`adm_page` の登録の正規表現（`/^[a-zA-Z0-9_.:-]+$/`。`AdmManagementController::storePage`）に収まる。

enum は次を持つ（名前は仮置きでなく決定。実装でぶれないため）: `values()`（全値の配列）、`label()`（画面に出す日本語名）、`group()`（ロール編集の見出し）、`menuOrder()`（メニューと `/` の行き先の並び。整数を返すメソッド）、`requires()`（保存時に一緒に要る ID の配列。3.3）。

### 3.2 `adm_page` の行とコードの食い違いを防ぐ方法（比較と推奨）

制約: `adm_permission.adm_page_id` は `adm_page` への**外部キー**なので、許可を付けるページの行が `adm_page` に無いと INSERT が失敗する（**読んだ**）。外部キーを外すにはスキーマ変更が要る。

| 案 | 内容 | 長所 | 短所 |
| --- | --- | --- | --- |
| A seed | デプロイのたびに seeder で enum の全値を `adm_page` に入れる | 行が先に揃う | seed を流し忘れるとロールの保存が失敗する。本番で seeder を流す手順が要る（`AdminAccountSeeder` は初期アカウント用で、毎回は流さない） |
| B 起動時の同期 | アプリの起動ごとに差分を入れる | 流し忘れが無い | 全リクエストで書き込みの可能性がある。複数の FPM で競合する。読み取りのたびの副作用 |
| C コードが正本で、`adm_page` は使わない | enum だけで判定し、`adm_permission.adm_page_id` に enum の値を直接入れる | 食い違いが起きない | 外部キーがあるので、`adm_page` の行が無いと入らない。外部キーを外すマイグレーションが要り、H4・「スキーマ変更なし」から外れる |
| **D（推奨）コードが正本。許可を保存するときに、選んだページの行を無ければ作る** | ロール保存のトランザクション内で、選ばれた enum の値ごとに `AdmPage::firstOrCreate(['id' => $value])` してから `permittedPages()->sync()` | スキーマ変更なし。seed も起動時の書き込みも要らない。UI が出す候補は enum だけなので、`adm_page` に enum 外の値は入らない。読み取り（判定）に副作用が無い | `adm_page` に、enum に無い古い行（コードから消したページ）が残りうる |

**決定: D**。古い行は判定に影響しない（判定は enum の値を起点にし、enum に無い値の `adm_permission` の行は無視する。fail-closed）。ページ画面（`adm.pages.*`）は、enum と `adm_page` の突き合わせ（「行が無い」「enum に無い古い行」）を読み取りで見せるだけにする（6.4）。

### 3.3 ルートとページ ID の対応（決定）

`routes/web.php` の全ルート（**読んだ**）の割り当て。**ページ ID が付く**・**スーパー管理者専用**・**認証だけ**・**ゲスト**のいずれかを、全ルートに必ず付ける（9 節のテストで固定）。

| ルート | 割り当て | 現状（第 1 段） | 変更 |
| --- | --- | --- | --- |
| `GET /login`・`POST /login`（guest） | ゲスト | guest | 変更なし |
| `POST /logout` | 認証だけ | auth | 変更なし（権限が無くてもログアウトできる） |
| `GET /` | 認証だけ（行き先は 6.3 で決める） | auth | 行き先を、許可された最初のページにする |
| `GET /dashboard`・`/dashboard/access-status`・`/dashboard/retention-status` | `dashboard` | 全員 | `page.access:dashboard` |
| `GET /player/list` | `player.list` | 全員 | `page.access:player.list` |
| `GET /player/index` | `player.detail` | 全員 | `page.access:player.detail` |
| `GET /player/log` | `player.log` | 全員 | `page.access:player.log` |
| `GET /master-import`・`/target`・`/artifact-list`・`/all-sheets`・`/spreadsheets`・`/sheets`・`/preview` | `master.view` | 全員 | `page.access:master.view`（画面と、画面が読む GET を 1 つに束ねる。画面だけ開けて中身が 403 になる状態を作らない） |
| `POST /master-import/build`・`/finalize` | `master.build` | スーパー管理者 | `page.access:master.build`（build 環境で成果物を作る・確定する。**稼働中の版は変えない**） |
| `POST /master-import/import` | `master.import` | スーパー管理者 | `page.access:master.import`（成果物を取り込み、`start_at` で**配信の版を予約・切り替える**。本番に効く） |
| `POST /master-import/rollback`・`/cancel-schedule`・`/deactivate`・`/activate` | `master.switch` | スーパー管理者 | `page.access:master.switch`（**いま配信される版を変える・止める・再開する・予約を取り消す**。緊急停止を含む） |
| `POST /master-import/cleanup`・`/resolve-unknown` | `master.maintenance` | スーパー管理者 | `page.access:master.maintenance`（版の DB の掃除〔DROP〕・不明状態の片付け。通常の運用ではなく、復旧・保守） |
| `POST /master-import/clear-cache` | `master.import`・`master.switch`・`master.maintenance` の**いずれか 1 つ** | スーパー管理者 | `page.access:master.import,master.switch,master.maintenance`（「いずれか」。import・activate などの後の警告 `schedule_cache_not_invalidated` を `clear-cache` で再試行するのが通常の運用〔`.claude/tool.md`〕なので、`master.import` だけの担当者にも `master.maintenance`〔DROP を含む〕を要求しない） |
| `GET・POST・PUT /adm/accounts*`・`/adm/roles*`・`/adm/pages*`（15 本） | **スーパー管理者専用** | `super.admin` | `super.admin` のまま |

**マスターの書き込みを 4 つに分ける理由（決定）**: 危険度と担当が違う。build・finalize は開発・QA 側の作業で本番に影響しない。import は本番の配信の予定を入れる。rollback・activate・deactivate・cancel-schedule は「いま配信している版」を直接変える（事故対応を担う人にだけ許したい）。cleanup・resolve-unknown は復旧・保守。`clear-cache` は通常の運用の再試行にも使うので、import・switch・maintenance のどれかがあれば通す（下の「いずれか」）。1 つに束ねると、build だけ任せたい担当者に deactivate（緊急停止）まで渡ることになる。分けすぎ（10 本を 10 個）にしない理由は、ロール編集のチェックボックスが多すぎて設定を間違えるため。

**`resolve-unknown` を `master.maintenance` に置く理由（決定。読んだ）**: `MasterResolveUnknownService` は、`register_unknown`（sys への COMMIT の成否が不明）の run を片付ける操作で、sys に登録済みなら run を成功に直し、未登録なら `DROP DATABASE IF EXISTS` で版の DB を消す。つまり**どの版が配信に載るかの確定と、DB の DROP を伴う**ので、`cleanup` と同じく慎重な担当に限る。

**複数 ID の「いずれか」（決定）**: `page.access` は 1 つ以上の ID を受け、**いずれか 1 つ**を許可されていれば通す（4.1）。使うのは `clear-cache` だけ。分け方の論点は 11 節 D3。

**ID の相互関係（決定）**: 判定は ID ごとに独立で、書き込みの ID は `master.view` などを**含意しない**（暗黙の含意は判定を読みにくくする）。ただし書き込みの画面は `master.view` が無いと開けず、`/` の行き先（6.3）も `dashboard`・`master.view`・`player.list` のどれかが要るので、**ロールの保存時に依存を検証する**。満たさない保存は**検証エラー**（画面に理由を出す。自動で足さない。人が見える形で付ける）。

| 選んだ ID | 一緒に要る ID |
| --- | --- |
| `master.build`・`master.import`・`master.switch`・`master.maintenance` | `master.view` |
| `player.detail`・`player.log` | `player.list` |

（`master.view`・`player.list`・`dashboard` 自体は依存なし。依存は `AdminPage::requires()` に持つ。）これで、1 つでもページを許可されたロールは、依存の結果、`/` の行き先になりうる 3 ID のどれかを必ず持つ。ただし**複数ロールの和集合**でなく、**1 つのロールの中**で検証する（ロールを外すと壊れる組み合わせを作らないため。アカウントのロール付け外しでは検証しない。依存がロールの中で満たされていれば、どのロールの組み合わせでも満たされる）。

**`player.list`・`player.detail`・`player.log` を分ける理由（決定）**: 画面（ページ）単位の要件（H1）に合わせる。プレイヤー詳細は `sys_player` の基本情報だけ、履歴は全シャードのログで、見せる範囲が違う（`.claude/tool.md`）。画面間のリンク（一覧の行 → 詳細 → 履歴タブ）は、許可されていないページへのリンクとして残りうるので、リンク先が 403 になることを許容し、リンクの非表示は 6.5 で行う。

### 3.4 スーパー管理者専用のまま残すもの（決定）

アカウント・ロール・ページの管理（`adm/*`）。**ページ ID を付けない**（付けられない）。理由: 権限を変える権限を担当者に渡すと、その担当者が自分のロールに任意のページを足せるので、権限の分離が成り立たない。誰もが自分に権限を付けられないようにするため、`super.admin` を残す。担当者のパスワードの変更もここに含まれる（スーパー管理者だけ）。

### 3.5 フレームワークが登録するルートと `storage.local`（決定。一部未確認）

- `/up`: `bootstrap/app.php` の `health: '/up'`（**読んだ**）。認証なしで応答する前提のルートなので、9 節の検査の明示リストの例外にする
- `storage.local`: `config/filesystems.php` の `local` ディスクに **`'serve' => true`**（root は `storage/app/private`。**読んだ**）。`serve` が真だと、Laravel が `storage/{path}` のルート（`storage.local`）を登録し、`auth` を通らない。公開される範囲は、このディスクの root 以下のファイルで、**署名なしで返るか・署名つきの URL だけか**はフレームワークの実装による（vendor は読んでいないので**未確認**。私が知る範囲では private のディスクは署名つきの一時 URL だけだが、確かめていない）。このディスクを使う側は `MasterImportController` の `Storage::put/get/exists`（キャッシュのファイル）で、**HTTP で配る使い方・`temporaryUrl` の呼び出しは `tool/app` に無い**（読んだ）
- **決定: (ii) `local` ディスクの `serve` を `false` にする**（PR 1 に含める。`storage.local` が消えるのは挙動の変更だが、tool に配信の用途が無いので、画面・ルートの結果は変わらない。PR 1 の確認に「`storage.local` が無い」を書く）。理由: HTTP で配る用途が無いので、認証なしの入口を残す理由が無い。`serve` を落とせば `storage.local` は登録されず、9 節の例外リストも `/up` と `/login` だけで済む。(i) 例外リストに載せて残す案は、署名つきの前提が未確認なので採らない
- **`_inertia/devtools/*`（実装 PR 1 のレビューで判明）**: `inertiajs/inertia-laravel` の DevTools が、`APP_ENV=local` のときだけ `GET _inertia/devtools/entries`・`GET _inertia/devtools/entries/{id}` を認証なしで登録する（`route:list` で実測。testing・production・qa では登録されない。`Authorize` の中身は vendor を読んでいないので未確認）。9 節の検査は testing で走るので、これらは検査に出ない。本番・QA には出ないことをテストで固定し、local の公開をどうするか（設定で切る・許容する）は人の判断事項
- 実機の `php artisan route:list` は実行できないので、登録されるルートの全部は**未確認**。実装 PR で `route:list` を確かめ、`serve` を落とした後に `storage.local` が無いことと、認証なしのルートが `/login`・`/up` だけであることを PR 本文に書く（11.2）

## 4. 判定

### 4.1 ミドルウェア（決定）

- `App\Http\Middleware\EnsurePageAccess`（別名 `page.access`）。使い方: `->middleware('page.access:master.build')`。引数は 1 つ以上のページ ID（enum の値。Laravel のミドルウェア引数のコンマ区切り。例 `page.access:master.import,master.switch,master.maintenance`）。**複数のときは、いずれか 1 つでも許可されていれば通す**
- 判定: 引数の ID を `AdminPage::tryFrom()` で enum に直す。**直せなければ（付けた ID が enum に無い）`LogicException`**（設定の誤り。500 になるが、9 節のテストで全ルートを検査するので本番には出ない）。ログインしていなければ（`auth` の後ろに置くので通常は来ない）`abort(403)`。どの ID についても `$account->canAccessPage($page)` が false なら拒否（1 つでも true なら通す）。警告ログの「要求されたページ ID」は引数の全部
- 認証（`auth`）の後ろに置く。`web.php` では `auth` グループの中の各ルート・グループに付ける

### 4.2 許可リストの判定（決定）

`AdmAccount::canAccessPage(AdminPage|string $page): bool`:

1. スーパー管理者（`isSuperAdmin()`）は常に可
2. それ以外は、**所属ロールのどれか 1 つ**の `adm_permission` に、そのページの行があれば可（和集合。ロールを足すほど許可が増える。拒否の指定は無い）
3. 引数が enum の値でなければ不可（enum に無い古い行は無視する）
4. 所属ロールが無い、許可が空 → **不可（fail-closed）**

1 リクエスト内で何度も聞かれる（ミドルウェア・メニュー用の共有プロップ）ので、許可済みページ ID を 1 回のクエリで引き、**そのリクエストの間だけ**保持する（次のリクエストには持ち越さない。保持のしかたは実装で決める）。

### 4.3 既存の関数の扱い（決定）

`CLAUDE.md` の「呼び出し元の無い関数も削除しない。テストで動作を固定する」に従い、**削除でなく置き換え**にする。

| 既存 | 扱い |
| --- | --- |
| `AdmAccount::canAccessPage(string $pageId)` | **同名のまま、中身を許可リストに置き換える**（引数は `AdminPage\|string`）。ルートから初めて呼ばれる。`AdmPermissionTest` のうち拒否リストを前提にしたテストを、許可リストの期待に**書き換える**（削除でなく、新しい意味で固定し直す） |
| `AdmRole::deniedPages()` | **`permittedPages()` に改名**する。呼び出し元はテストだけ。意味が反転するので、古い名前を別名で残さない（読み違いの元になる）。改名はコミットを分けず、同じ PR でテストごと直す |
| `AdmPage::denyingRoles()` | **`permittingRoles()` に改名**する。同じ理由 |
| `AdmPermission`（モデル） | 変えない。docblock・コメントの「拒否」を「許可」に直す |

### 4.4 第 1 段の `super.admin` との関係（決定）

| 対象 | 第 2 段の最終形 |
| --- | --- |
| `adm/*` の 15 ルート | `super.admin` を**残す**（3.4） |
| マスターの書き込み 10 本 | `super.admin` を**外し**、3.3 の `page.access:master.*` に**置き換える**（スーパー管理者は `canAccessPage` が常に可なので、スーパー管理者の挙動は変わらない） |
| 読み取り（GET）・ダッシュボード・プレイヤー | 第 1 段は全員可 → `page.access:*` を**新たに付ける**（PR 4 で入る。10 節） |

`EnsureSuperAdmin` は `adm/*` のために残るので、クラスも別名も削除しない。

### 4.5 優先順位（決定）

`bootstrap/app.php` で、`EnsurePageAccess` も `EnsureSuperAdmin` と同じく `prependToPriorityList(before: SubstituteBindings::class, ...)` を呼ぶ。**ルートモデルバインディングより前**に判定する。理由は第 1 段と同じ（後ろだと、権限の無い担当者に、存在しない ID は 404・存在する ID は 403 と見えてしまう）。今、`page.access` を付けるルートにモデルバインディングは無いが、将来のために固定する。`prependToPriorityList` を 2 回呼んだときの並び（**読んだ**範囲では問題ないが、実行では**未確認**）は、9 節のテストで固定する（`adm/accounts/99999/edit` を担当者で開いて、404 でなく 403）。

### 4.6 拒否の応答（決定）

- HTTP 403。`abort(403, 'このページを開く権限がありません。')`（本文にページ ID・ロール名・他のアカウントの情報を出さない）
- 警告ログ（`Log::warning`）: アカウント ID・メソッド・パス・要求されたページ ID。**本文・クエリ・メールアドレスは残さない**（第 1 段の `EnsureSuperAdmin` と同じ流儀）
- Inertia の XHR（`axios` の POST）の 403 は、画面側が既にエラーとして扱える形で返る（`MasterImport/Index.vue` の扱いは**未確認**。実装のときに、403 の文言が画面に出ることを実機で確かめる。11 節）

### 4.7 キャッシュ（決定: しない）

判定をキャッシュ（Redis・アプリのキャッシュ）に載せない。**リクエストごとに DB を引く**（1 クエリ。インデックスは主キーで足りる）。理由: アカウント・ロール・ページの数が少なく（運営ツールの担当者は数人）、キャッシュの無効化（ロールの保存・アカウントのロール変更・ロールの付け外しの全経路）を設計・テストするコストと、無効化漏れ（権限を外したのに効き続ける）のリスクのほうが大きい。権限の変更は**次のリクエストから即時に効く**。

## 5. DB

### 5.1 スキーマ変更（決定: 要らない）

`adm_role`・`adm_page`・`adm_permission`・`adm_account_role` の**列・索引・外部キーを変えない**。マイグレーションは**追加しない**。許可リストの行は `(adm_role_id, adm_page_id)` の存在で表せるので、列は足りる（`created_at`・`updated_at` は `attach` で入る）。

### 5.2 `adm_permission` の意味の変更（拒否 → 許可）の反映範囲（決定）

| 場所 | 直すこと |
| --- | --- |
| マイグレーション `2026_01_01_000001_create_game_tables.php` | **書き換えない**（適用済みのファイル。`.claude/database.md` の既存ファイルの扱いに従う）。列のコメントは「ロールID」「ページID」のままで、意味は変わらない（テーブルのコメントに「拒否」とは書いていない。**読んだ**） |
| モデル `AdmRole`・`AdmPage`・`AdmPermission`・`AdmAccount` | メソッド名と docblock（4.3） |
| `.claude/tool.md` の「権限」の節 | 「拒否リスト」「残課題」「許可リストにする場合… 反転の移行が要る」を、許可リストの現状に書き直す（実装 PR で） |
| `tool/tests/Feature/AdmPermissionTest.php` | 拒否の語・期待を許可に（4.3） |

### 5.3 移行（決定: 要らない）

H4: 本番などの DB の `adm_permission` は空。**反転の移行は書かない**。ただし、PR の本文と実装の確認で、**各環境の `adm_permission` が空であることを 1 回確かめる**（空でない環境があれば、その行は「許可」の意味に変わる。人の決定の前提が崩れるので、実装を止めて人に聞く。11 節 D1）。

## 6. 画面

### 6.1 ロールの作成・編集（決定）

`resources/views/adm/roles/create|edit.blade.php`（Blade のまま。画面の作り直しはしない）。ロール名の下に、`AdminPage::group()` ごとの見出しでページのチェックボックスを並べる（値は enum の `value`、ラベルは `label()`）。保存は `permittedPages()->sync()`。`AdmManagementController::storeRole`・`updateRole` で、`pages` の各値を `Rule::in(AdminPage::values())` で検証する（enum 外は 422）。続けて 3.3 の依存（`requires()`）を検証し、満たさなければ**検証エラー**（「`master.build` を許可するには `master.view` も要ります」の形で、画面に理由を出す）。保存の前に 3.2 のとおり `adm_page` の行を作る。1 つのトランザクション（`admin` 接続）で行う。

### 6.2 アカウントの作成・編集（決定）

`adm/accounts/create|edit.blade.php` に、ロールのチェックボックスを足す（候補は `adm_role` の全行）。保存は `roles()->sync()`。`Rule::exists('admin.adm_role', 'id')` で検証する。**スーパー管理者のアカウントの編集画面にはロールの欄を出さない**（ロールに依らず常に可なので意味が無い。付与済みの行があっても判定に使わない）。

### 6.3 ログイン後の行き先と 403 の画面（決定）

- `GET /` と、ログイン成功後の既定の行き先を、**許可された最初のページ**（`AdminPage` の `menuOrder()` 順。画面になるのは `dashboard`・`master.view`・`player.list`）にする。3.3 のロール保存時の依存の検証により、1 つでも許可を持つロールは、この 3 つのどれかを必ず持つ（`master.build` だけ・`player.log` だけの許可で `/` が 403 になる状態を作らない）。`LoginController` の `intended('/dashboard')` は `intended('/')` にする（`/` で振り分ける）
- 許可されたページが 1 つも無いアカウント（ロール無し・許可が空。または依存の検証を通らない経路〔DB の直接編集〕で作られた行）は、`/` で 403 になる。このときのために、`errors/403.blade.php`（無ければ新設）に**「権限がありません。管理者に連絡してください」と、ログアウトのフォーム**を置く（ログアウトは認証だけのルートなので 403 にならない）
- 理由: 担当者に `dashboard` の許可が無いまま `/dashboard` に飛ばすと、ログインした直後に 403 になり、原因が分からない

### 6.4 ページ画面（`adm.pages.*`）（決定）

3.2 のとおりコードが正本なので、画面から**任意のページ ID を作る・名前を変える**ことは、意味が無く、`adm_permission` が外部キーで参照している行の改名は失敗する（外部キーの更新の動作は未指定＝既定の制限）。`adm.pages.index` は、enum の全値と `adm_page` の行の突き合わせ（「行あり」「行が無い（許可が付くと作られる）」「enum に無い古い行」）を出す**読み取りの画面**に変える。`storePage`・`updatePage`・`createPage`・`editPage` と**そのルートは残す**（削除しない規約。テストで固定する）が、`id` の検証を `Rule::in(AdminPage::values())` に狭める（enum 外は 422）。画面からの導線（作成・編集のリンク）は外す。

### 6.5 メニューとボタンの出し分け（決定）

- `HandleInertiaRequests::share` に `auth.permitted_pages`（許可されたページ ID の配列。スーパー管理者は全 ID）と `auth.is_super_admin`（真偽値）を足す。メールアドレスなど他の項目は増やさない
- `DashboardLayout.vue`: 側面メニューの `/master-import` と、ヘッダーのロゴの `/dashboard` リンクを、`permitted_pages` に応じて表示する。`MasterImport/Index.vue`: build・import などの書き込みのボタンを、`master.build`・`master.import`・`master.switch`・`master.maintenance` に応じて**非表示にする**（押すと 403 になるボタンを出さない）。Blade（`players/*`・`dashboard.blade.php`）: 一覧から詳細・履歴へのリンクを、`$account->canAccessPage()` で出し分ける
- `adm/*` への導線は、**スーパー管理者にだけ**側面メニューに出す（`auth.is_super_admin` が真のとき、アカウント・ロール・ページの 3 項目。担当者には出さない。出さなくても 403 になる）。権限の設定が URL の直打ちだと設定の運用で迷うため。PR 4 で入れる
- **サーバー側の判定（4 節）が正で、画面の非表示は見た目だけ**。非表示を信用しない。共有プロップは、権限を変えた次のリクエストから変わる（ページの再読み込みで反映）。押した瞬間に 403 になっても、サーバーの判定が正しい

## 7. スーパー管理者の保護

| 懸念 | 扱い（決定） |
| --- | --- |
| 最後のスーパー管理者を消せる・締め出せる | アカウントの**削除のルートが無い**（読んだ）ので、画面からは消せない。ロールで締め出せない（スーパー管理者は `canAccessPage` で常に可。ロールの設定に依らない）。名前・メールアドレスは画面から変えられない（第 1 段。`AdmManagementController::updateAccount`）。他のアカウントを同じメールアドレスにできない（unique。`SuperAdminGateTest` が固定済み）。**DB を直接書き換える操作・環境変数 `ADMIN_INITIAL_EMAIL` の変更**はこの保護の外（運用の注意。8.4） |
| 自分のロールを外せるか | 権限を変えられるのはスーパー管理者だけ（`adm/*`）。スーパー管理者はロールに依らず常に可なので、**自分のロールを外しても自分は締め出されない**。担当者は権限の管理画面に入れないので、自分のロールを変えられない |
| 権限の変更が自分自身に効く場合 | 上の 2 つにより、自分に効くのはスーパー管理者の操作だけで、スーパー管理者の権限は変わらない。したがって**自己ロックアウトの経路は無い**。ログイン中の担当者のロールをスーパー管理者が変えると、その担当者の**次のリクエストから**変わる（4.7。セッションの失効は要らない） |
| ロールを付けたスーパー管理者 | 付いていても判定には使わない。画面にも出さない（6.2） |

将来、権限の管理を担当者に委ねる場合は、別の設計にする（権限昇格の防止が要る）。

## 8. セキュリティ・運用

### 8.1 権限の変更のログ（決定: ログ出力だけ。テーブルは作らない）

`AdmManagementController` の `storeRole`・`updateRole`（許可するページの変更）、`storeAccount`・`updateAccount`（ロールの付け外し・パスワードの変更）で、`Log::info` に残す。

| ログ | 項目 |
| --- | --- |
| ロールの許可の変更 | 実行したアカウント ID、ロール ID、追加したページ ID の配列、外したページ ID の配列 |
| アカウントのロールの変更 | 実行したアカウント ID、対象のアカウント ID、追加・外したロール ID の配列 |
| パスワードの変更 | 実行したアカウント ID、対象のアカウント ID（**パスワードの値・ハッシュは残さない**） |

「いつ」はログの時刻。**テーブルにしない理由**: 変更はスーパー管理者だけが行い（数人・低頻度）、閲覧の要件（画面・検索）が無い。テーブルにすると、スキーマ変更とマイグレーションが要り、H4 の「スキーマ変更なし」から外れる。ログの保管先・保管期間は本設計では決められない（本番のログ基盤は**未確認**。11 節 D5）。

### 8.2 パスワード変更とセッション（決定）

担当者のパスワードを変えたとき、そのアカウントの**既存のセッションと remember cookie を失効させる**。

1. `sessions` の `user_id` の行を削除する（ドライバが `database` のとき）
2. **`remember_token` を `Str::random(60)` で作り直して保存する**。理由: ログイン画面に「ログイン状態を保持する」があり（`login.blade.php`）、`LoginController` は `Auth::attempt($credentials, $request->boolean('remember'))` で remember cookie を発行する。**パスワードの変更だけでは `remember_token` は変わらず**（`AdmManagementController::updateAccount` は `password` だけを更新する。**読んだ**）、`sessions` の行を消しても remember cookie で再ログインされる。`remember_token` を変えると、古い cookie は無効になる

3. **認証済みルートに `AuthenticateSession` を付ける**（`routes/web.php` の `auth` グループ。`auth` の後ろ）。セッションにパスワードのハッシュを持たせ、DB と合わなくなったセッションを無効にする（ログイン画面へのリダイレクト。XHR は 401）。理由: 当初は 1 と 2 で足りるとして `AuthenticateSession` を使わなかったが、**`.env.example` の `SESSION_DRIVER` の既定が `file` で、`sessions` の削除は `database` のときだけ効く**。実機（`file`）で、担当者でログインしたまま、スーパー管理者がパスワードを変えても、担当者が次のリクエストで `/master-import` を開けた（**確かめた**）。`AuthenticateSession` はドライバに依らず効く。1 は `database` のときの二重の防御として残す

**自分自身のパスワードを変えたときも同じ**で、その場でログアウトされる（現在のセッションも失効する。仕様。再ログインすればよい）。9 節に「自分のパスワードを変えると、現在のセッションが失効する」のテストを入れる。全体の理由: 退職・異動に伴うパスワード変更のときに、盗まれたセッション・cookie が残るのを防ぐ。

**権限を落としたとき**（ロールを外した・ロールの許可を減らした）は、判定が毎回 DB なので**即時に効き**（4.7）、セッションの失効は要らない。ただし**アカウントを使えなくしたい**ときは、ロールを全部外すだけでなく、パスワードの変更と、上の 2 つの失効を組にする（8.5）。`SESSION_DRIVER` が `database` でない環境では、`sessions` の削除は効かないが、`AuthenticateSession` と `remember_token` の作り直しが効く（本番の設定は**未確認**。11 節 D5）。

### 8.3 公開リポジトリへの記載

この文書・実装・PR に、本番のホスト名・アカウント・メールアドレス・パスワード・トークンを書かない。例は `admin@example.com`・`operator@example.com`（テストと同じ）に限る。

### 8.4 その他の運用の注意（決定）

- スーパー管理者の判定は `name` と `email`（`config('auth.super_admin_email')`）。`ADMIN_INITIAL_EMAIL` を後から変えると、既存のスーパー管理者アカウントの email と一致しなくなり、**誰もスーパー管理者でなくなる**（第 1 段から変わらない。`.claude/tool.md`）。権限の運用の注意として `.claude/tool.md` に書く
- ロール ID は作成後に変えられない（既存の画面でも無効）。ロール名は変えられる

### 8.5 離任時の手順（決定）

アカウントの削除・無効化の手段は無いので、離任する担当者は次の順で使えなくする: ① ロールを全部外す（権限が無くなる。`/` で 403 になる）→ ② パスワードを変更する（本人が知らない値にする）→ ③ ②の保存でセッションと `remember_token` が失効する（8.2。コードが行う）。これでログインも既存のセッション・cookie も使えなくなる。②を忘れるとログインはできてしまう（ただし権限は無い）。

## 9. テスト方針

`tool/tests/Feature/` に置く。DB は既存の `SuperAdminGateTest` と同じく `admin` 接続を `migrate:fresh` する。

| 固定すること | テスト |
| --- | --- |
| 許可なしは 403（ロール無し・許可が空・別のページだけ許可）。許可ありは通る。ロールが複数のとき和集合 | `PageAccessTest`（ページ ID ごとに代表のルートで。マスターの書き込みは 4 つの ID それぞれで、別の ID の許可だけでは 403） |
| スーパー管理者は、許可が無くても常に可 | `PageAccessTest` |
| 名前が `admin` でも、メールアドレスが違えば許可リストで判定される | `PageAccessTest`（第 1 段のテストの流儀） |
| `adm/*` は、どんなロール・許可があっても担当者は 403（`master.*` を全部許可しても入れない） | `SuperAdminGateTest` を残す・足す |
| 判定の優先順位。存在しない ID（`/adm/accounts/99999/edit`）を担当者で開いて 404 でなく 403 | `SuperAdminGateTest` |
| 拒否したときの警告ログ（アカウント ID・パス・ページ ID。本文・メールアドレスが無い） | `PageAccessTest` |
| **ルートの付け漏れの検出**: `Route::getRoutes()` の全ルートを走査し、次を検査する。(a) 除外は **(メソッド, URI) の明示リスト**だけ（比較は、`Route::getRoutes()` の `GET|HEAD` から `HEAD` を除いたメソッドと、先頭の `/` を揃えた URI〔`up` は `/up`〕で行う）: `GET /login`・`POST /login`（`guest`。ここだけ）・`GET /up`（ヘルスチェック。認証なしが前提）。3.5 で `serve` を落とすので `storage.local` は除外に入れない（落とさない場合だけ、その (GET, `storage/{path}`) を入れる）。「`guest` を持つルートを除外」のような条件にしない（`guest` を付けた新しいルートが素通りするため）。(b) 除外以外の全ルートに **`auth` が付いている**（`page.access`・`super.admin` は未認証を弾かないため）。(c) 同じく `page.access` か `super.admin` のどちらかが付いている（`POST /logout`・`GET /` は認証だけなので、これも明示リストの例外として「`auth` だけでよい」リストに入れる）。(d) `page.access` の引数が全部 enum の値。(e) **実行時に**、各ルートの `$route->excludedMiddleware()` が空である（グループ・コントローラーの `middleware()`・`bootstrap/app.php` 経由の除外も捕まえる。`routes/web.php` のファイルを読んで `withoutMiddleware` を探す方式は、補助にとどめる）。ルートを外す抜け道を塞ぐ。(f) enum の全値が少なくとも 1 つのルートに付いている（使われない ID を残さない）。新しいルートを足して付け忘れると落ちる | `RouteAuthorizationCoverageTest` |
| 許可の保存: ロール保存で、選んだページが `adm_permission` に入り、`adm_page` の行が無ければ作られる。enum 外の値は 422。外したページは消える。**依存の検証**: `master.build`・`master.import`・`master.switch`・`master.maintenance` を `master.view` 無しで、`player.detail`・`player.log` を `player.list` 無しで保存すると検証エラー（画面に理由が出る。保存されない）。依存を満たせば保存できる | `AdmManagementTest` に足す |
| `clear-cache` は `master.import`・`master.switch`・`master.maintenance` のどれか 1 つで通り、`master.build` だけ・`master.view` だけでは 403。`cleanup`・`resolve-unknown` は `master.maintenance` だけで通り、`master.import` だけでは 403 | `PageAccessTest` |
| アカウントのロール付与: 存在しないロール ID は 422。スーパー管理者の編集画面にロール欄が出ない | `AdmManagementTest` |
| 既存の関数: `canAccessPage()`・`permittedPages()`・`permittingRoles()` が許可リストとして動く。enum に無い `adm_permission` の行は無視する | `AdmPermissionTest`（書き換え） |
| 画面の出し分け: 共有プロップ `auth.permitted_pages` が、担当者は許可されたページ ID・スーパー管理者は全 ID を返す。`/` の行き先（許可された最初のページ。1 つも無ければ 403 の画面にログアウトのフォームがある） | `PageAccessTest`（Inertia の共有プロップは `assertInertia` で）。ボタンの非表示は、Vue の描画のテストの仕組みがあるかが**未確認**（11 節 D5）。無ければ、共有プロップの値までをテストで固定し、ボタンは実機で確かめる |
| 判定のクエリ数: 1 リクエストで判定の SELECT が 1 回（インスタンスでの保持） | `PageAccessTest`（クエリ数の検査） |
| 権限の変更のログ | `AdmManagementTest`（`Log::spy`。パスワードの値が出ない） |
| パスワード変更で、そのアカウントの `sessions` の行が消え、**`remember_token` が変わる**（変更前の値と異なり、長さ 60）。他のアカウントの `sessions`・`remember_token` は変わらない。パスワードを変えない更新では変わらない | `AdmManagementTest` |
| **自分のパスワードの変更**: 自分のパスワードを変えると、現在のセッションが失効し、`remember_token` も変わる（その場でログアウトされる。8.2） | `AdmManagementTest` |

## 10. 実装の分割（PR を 4 つ）

小さい順。**PR 1〜2 は、画面・ルートの結果を変えない**（第 1 段のまま。PR 1 で `local` ディスクの `serve` を落とすので、認証なしの `storage.local` が消える点だけが違う）。

| PR | 範囲 | 確認 |
| --- | --- | --- |
| 1 | `AdminPage` enum、`local` ディスクの `serve` を `false`（3.5）、`EnsurePageAccess`（alias・優先順位の登録。**ルートにはまだ付けない**）、`canAccessPage` の許可リスト化、`permittedPages()`・`permittingRoles()` への改名、`AdmPermissionTest` の書き換え、`PageAccessTest`（ミドルウェアを直接ルートに付けたテスト用ルートで）、`HandleInertiaRequests::share` の `auth.permitted_pages`・`auth.is_super_admin`、`RouteAuthorizationCoverageTest` の枠（この時点は「全ルートに付く」でなく、検査の仕組みだけ） | `make tool-check`。既存のテストが変わらず通る（ルートに付けていないので、挙動は第 1 段のまま） |
| 2 | ロール編集の許可ページのチェックボックス、アカウント編集のロールのチェックボックス、`adm_page` の行の作成（3.2）、ページ画面の読み取り化（6.4）、権限の変更のログ（8.1）、パスワード変更のセッション・`remember_token` の失効（8.2）、ロール保存時の依存の検証（3.3） | `make tool-check`。スーパー管理者でロール・アカウントを設定でき、担当者は `adm/*` に入れない。**実機で画面を確かめる**（Blade の画面。録画はしない）。この時点で許可を付けても**まだ効かない**（判定をルートに付けていないため） |
| 3 | 許可の付与（運用。コードなし。10.1 の 3 段）。各環境で、運用の担当者にロールと許可を付ける | 担当者ごとに、スーパー管理者が**アカウント編集画面（付けたロール）とロール編集画面（そのロールの許可）の両方**を見て、許可の和集合が意図どおりか確かめる（実効許可の一覧画面は無い）。担当者ごとの確認表（担当者 × 必要なページ ID）を PR の本文に作り、画面と突き合わせる。依存（3.3）が検証されているので、`master.*` があれば `master.view` もあるはず |
| 4 | 判定の有効化: 3.3 の全ルートに `page.access` を付ける（マスターの書き込みは `super.admin` を `page.access:master.*` に置き換え）、`/` の行き先と 403 の画面（6.3）、メニュー・ボタンの出し分け・スーパー管理者の `adm/*` メニュー（6.5）、ルートの付け漏れのテスト（本検査にする）、`.claude/tool.md` の「権限」の節の書き直し | `make check`。実機で、担当者（許可あり・なし）とスーパー管理者の 3 種類で、メニュー・ボタン・403 を確かめる |

### 10.1 展開の順序と、担当者が困らないか

| 段 | 出すもの | 担当者への影響 |
| --- | --- | --- |
| 0（今） | 第 1 段のゲート。アカウント管理とマスターの書き込みはスーパー管理者だけ。読み取りは全員 | — |
| 1（PR 1） | ページ ID と判定を入れる（ルートには付けない） | **変わらない**（判定は動かない） |
| 2（PR 2） | 画面（ロール・アカウントの設定）を入れる | **変わらない**（設定しても効かない。メニューも変えない） |
| 3（運用） | 各担当者に、ロールと許可を付ける | **変わらない**（まだ効かない）。**この段で、全員分の許可を先に付ける**のが要点（4 段の直前に漏れが見つかるように） |
| 4（PR 4） | ゲートを許可リストに置き換える | 許可を付けた担当者は、今と同じ範囲に入れる。**許可を付け忘れた担当者は、ログインしても `/` で 403 になる**（ダッシュボード・プレイヤー・マスターの読み取りも許可リストになるため） |

**マスターを操作している担当者がいる場合**（今のところ、第 1 段の後は書き込みはスーパー管理者だけなので、実際に書き込める担当者はいないはず。ただし将来・環境によっては）: ① PR 4（4 段）を出す前に、その担当者に `master.view` と必要な `master.*` を付けておく。② 4 段の配備は、マスターの操作が走っていないときにする（画面の `target.running`〔`MasterDeployLock`〕で確かめる）。実行中のリクエストは、判定が済んだ後なので途中で止まらない。処理は `ignore_user_abort` で最後まで続く（`.claude/tool.md`）。③ 配備の後、担当者に書き込みが通ることを 1 回確かめる（`dry_run` でよいが、**`dry_run` も該当の `master.*` が要る**〔ルートの単位で判定するため。D4〕。`import` の `dry_run` はロックも取る〔`.claude/tool.md`〕ので、他の操作が走っていないときに行う）。

**ロールバック**: 4 段（PR 4）を元に戻す（revert）と、第 1 段のゲートの状態に戻る。**DB の変更は無い**（スキーマ・データとも）ので、データの巻き戻しは要らない。付けた許可（`adm_permission`・`adm_account_role`）は残り、再度出すときにそのまま使える。1〜2 段を戻す場合も、設定した行は残るが、判定が無いので効かない。

## 11. 未確認・人の決定が要る点

### 11.1 人の決定が要る点

| # | 点 | 選択肢 | 推奨 |
| --- | --- | --- | --- |
| D1 | 各環境の `adm_permission` が本当に空か（H4 の前提）。実装の前に 1 回確かめる必要がある | 空 / 空でない（空でなければ、その行を拒否として残すか削除するか） | 空であることを確かめ、確かめられたら PR 本文に「空だった」と書く。確かめられない環境は、実装を始める前に人が見る |
| D2 | 読み取り（ダッシュボード・プレイヤー・マスターの読み取り）も許可リストにする（PR 4 で、許可の無い担当者は何も見られなくなる） | A 全部を許可リストにする / B 書き込み系だけ許可リストにし、読み取りは全員（第 1 段のまま） | A。H1「運営の担当ごとに権限を分けたい」の範囲として。B は PR 4 の影響が小さい（付け忘れで担当者が 403 になる事故が無い）ので、段階を踏みたければ B から出して A へ進める。**この設計は A で書いた**。B にすると `player.*`・`dashboard`・`master.view` の ID と、6.3 の `/` の行き先が要らなくなる |
| D3 | マスターの書き込みの ID の分け方（3.3 の 4 つ）と、`clear-cache` の扱い | 4 つ / 1 つにまとめる / 操作ごとに 10 個。`clear-cache` は「`import`・`switch`・`maintenance` のいずれか」/ `master.maintenance` だけ / 独立の ID を足す。`resolve-unknown` は `maintenance`（DB の DROP と配信の確定を伴う）/ `master.switch` | 4 つ（`master.build`・`master.import`・`master.switch`・`master.maintenance`）。`clear-cache` はいずれか 1 つ（通常の運用の再試行に使うため。`master.maintenance` だけにすると `master.import` だけの担当者に DROP を渡すことになる）。`resolve-unknown` は `maintenance`。特に緊急停止・巻き戻し（`master.switch`）を import と分けるか、`clear-cache` の例外が許せるかは、運営の実際の担当の分け方に依る |
| D4 | `dry_run` を本実行と分けるか | 分けない（ルートの単位。推奨）/ 分ける（`dry_run` だけ許可する ID を足す。判定がリクエストの値に依る） | 分けない。分けるなら、コントローラーの中での判定になり、ルートの付け漏れのテストが効かなくなる |
| D5 | パスワード変更時のセッション・remember cookie の失効（8.2: `sessions` の削除と `remember_token` の再発行）を入れるか | 入れる / 入れない | 入れる。`AuthenticateSession`（8.2 の 3）と `remember_token` の再発行は `SESSION_DRIVER` に依らず効く。`sessions` の削除は `database` のときだけ。本番の `SESSION_DRIVER` が `database` かは確かめられていない |
| D6 | ロールの保存時の依存の検証（3.3）: `master.*` に `master.view`、`player.detail`・`player.log` に `player.list` | 検証エラー（推奨）/ 自動で足す / 検証しない（許可があっても `/` が 403 になる担当者が出る） | 検証エラー。自動で足さない（人が見える形で付ける） |
| D7 | `local` ディスクの `serve` を落とす（3.5） | 落とす（推奨）/ 残して例外リストに載せる（署名つきの前提を確かめた上で） | 落とす |

### 11.2 確かめられなかったこと（未確認）

- 各環境の `adm_permission` が空か（H4 は人の決定。DB は見ていない）
- remember cookie 経由の再ログインで、パスワードのハッシュがセッションに入るか（`AuthenticateSession` と remember cookie の相互作用）は、実機・テストとも未確認。`remember_token` の作り直しで古い cookie が無効になることは `AdmManagementTest` が見ている
- 本番・QA の `SESSION_DRIVER`（`database` 以外なら `sessions` の削除は効かない。`AuthenticateSession` と `remember_token` の再発行は効く）
- `storage.local` が署名なしで返るか（フレームワークの実装。vendor は読まない）と、登録されるルートの全部（`php artisan route:list`。実装 PR で確かめる。3.5）
- ログの保管先・保管期間（8.1）
- 複数 ID のミドルウェア引数（`page.access:a,b,c`）の挙動と、`master.import` だけの担当者が `clear-cache` を通ること（実装後に 9 節のテストで固定する）
- 画面の実機確認: Blade のロール・アカウントの編集画面、Vue のメニュー・ボタンの出し分け、403 を `MasterImport/Index.vue` が画面にどう出すか（4.6）
- `prependToPriorityList` を 2 回呼んだときの並び（4.5。コードの読みでは問題ないはずだが、実行していない）
- Vue の描画をテストする仕組み（Vitest など）が tool にあるか（9 節）
- `adm_page` の運用（3.2 の D の実際。行が先に無い環境で、許可の保存が通ること）
- 実機の担当者の人数・担当の分け方（3.3 の ID の分け方が実際の運用に合うか）
- 第 1 段のテストで固定している 403 の本文・ログの項目が、この設計の変更で変わらないか（実装のときに `SuperAdminGateTest` を流して確かめる）

## 12. 変更の一覧（実装 PR で触る場所）

| 場所 | 変更 |
| --- | --- |
| `tool/app/Support/AdminPage.php`（新規）・`tool/app/Http/Middleware/EnsurePageAccess.php`（新規）・`tool/bootstrap/app.php` | enum（3.1）・ミドルウェア（4.1）・alias と優先順位（4.5） |
| `tool/config/filesystems.php` | `local` の `serve`（3.5） |
| `tool/routes/web.php` | 3.3 のとおり、全ルートに付ける（PR 4） |
| `tool/app/Models/Admin/*` | 4.3 |
| `tool/app/Http/Controllers/AdmManagementController.php` | 6・8 |
| `tool/app/Http/Controllers/Auth/LoginController.php` | 行き先（6.3） |
| `tool/app/Http/Middleware/HandleInertiaRequests.php` | 共有プロップ（6.5） |
| `tool/resources/views/adm/*`・`errors/403.blade.php`・`players/*`・`js/Layouts/DashboardLayout.vue`・`js/Pages/MasterImport/Index.vue` | 画面 |
| `tool/tests/Feature/*` | 9 節 |
| `.claude/tool.md`（サーバー） | 「権限」の節の書き直し（実装 PR で）。`docs/tool/README.md` は、目次の要否を実装 PR で確かめる。この設計書の目次は `docs/README.md` の 1 行（この PR） |

## 13. 文書の更新（実装 PR で）

- `.claude/tool.md` の「権限」の節: 拒否リストの記述・「残課題」・「許可リストにする場合…反転の移行」を、4・6 節の現状に書き直す。`MasterImport` の説明の「HTTP」の表に、書き込み系ごとのページ ID を足す
- `docs/README.md`（サーバー）: 機能の設計の表にこの文書への行（この PR で足す）
