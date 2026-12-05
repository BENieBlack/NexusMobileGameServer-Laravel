# お知らせ（information）API 設計（S2）

機能 `information` のサーバーの API 設計。**新しい API は `POST /api/information/list` の 1 本だけ**で、あわせて **login（`POST /api/auth/login`）の応答に `information_list` を足す**。既読・未読数・本文の取得の API は作らない（既読は端末。本文は静的ファイル）。実装はまだ無い（S3）。

- 要件: `Nexus/docs/requirements/information.md`（**仕様の正本**。F / Q の節記号で指す）、全体設計: `Nexus/docs/design/information/overview.md`（マージ済み。N1〜N13・Q2〜Q7 はそこの記号）
- DB: [db.md](db.md)、シーケンス: [sequence.md](sequence.md)
- 形式（HTTP 299 + `error_code`、`updated_resources`）は `.claude/api.md`・`docs/api_resources.md`
- 凡例: 「読んだ」= コードを読んだだけ。「未確認」= 読んでも実行してもいない（確かめる段階を添える）。「仮置き」= AI が既定案で決めたもの（人の決定ではない）。サーバーは main `05e01748`。

## 1. 結論

| 項目 | 内容 |
| --- | --- |
| 新しい API | `POST /api/information/list`（Post 項目なし）。認証必須。応答は `information_list` |
| login の応答 | 既存の応答に **トップレベルのキー `information_list` を 1 つ足す**（`vip_login_bonus_calendar` の次）。項目は `POST /information/list` と同じ。0 件は `[]`。入力は足さない |
| 項目（1 件） | `sys_information_id`・`title`・`category`・`url`・`display_order`・`start_at`・`end_at`（null = 無期限）。**本文は含めない**（3 節） |
| 件数・並び | カテゴリごとに 10 件まで（最大 50 件）。応答全体は `display_order` 降順 → `start_at` 降順 → `id` 降順（4 節。仮置き） |
| 冪等 | `list` に冪等キーは付けない（**付けてはいけない**。2 節）。login は既存どおり（クライアントは毎回付ける。応答ごと 24 時間保存される） |
| 排他 | `player.lock` を通る（読み取りでも。直列化・409 の可能性。2 節） |
| 業務エラー | **無し**（0 件は空の配列。`GameErrorCode` を足さない）。共通エラー（401・409・503）のみ |
| `updated_resources` | 返さない（読み取りで trx を更新しないので、属性 `#[DoesNotReturnUpdatedResources]` は付けない。mailbox の `ListUseCase` と同じ。5.2 節） |
| 既存クライアントへの影響 | 既存のキーは変わらない。未知のキーを無視するかは S4 で確かめる（6 節） |

## 2. 共通（実物で確かめた事実。N11・N12）

### 2.1 ミドルウェアの通り方（読んだ）

| 項目 | 内容 |
| --- | --- |
| ルート | `POST /api/information/list` を、`api/routes/api.php` の認証つきグループ `Route::middleware(['auth.token', 'idempotency', 'player.lock'])`（L86 付近。`/auth/login`・`/mailbox/list` と同じグループ）に足す（Mailbox endpoints の近く）。このグループは外側の `maintenance` → `platform` → `master.version` の中にある（`api/routes/api.php` L52。読んだ） |
| 順序 | `maintenance` → `platform`（`X-Platform` 必須）→ `master.version` → `auth.token` → `idempotency` → `player.lock`（mailbox の api.md 2 節と同じ） |
| `idempotency`（`IdempotencyMiddleware`） | `X-Unique-Request-Identifier` が**無ければ素通り**（GET も素通り）。ヘッダーがあると、認証済みなら `idempotency:{player_id}:{id}:{path}` のキーで、**2xx の応答を gzip で 24 時間保存**し、同じキーの再送には保存済みの応答を返す（処理中の重複は 409）。2xx 以外（299 も含め、`getStatusCode() < 300` でないもの）は保存しない（読んだ）。 |
| `player.lock`（`LockPlayerRequest`） | **GET 以外の認証済みの全リクエスト**に掛かる（`isMethod('GET')` だけを除外。読み取りの `list` も POST なので対象）。`Cache::lock("player_request:{id}")` を最大 5 秒待ち、取れなければ **409（`error_code` 40900）**。ロックの置き場（Redis）に繋がらなければ **503（`error_code` 50300）**（読んだ。`docs/player_request_lock.md` 冒頭も「`*/list` など」が対象と書いている） |

### 2.2 決めたこと

| # | 決定 | 理由 |
| --- | --- | --- |
| N11 | **`POST /information/list` は上のグループ（`auth.token`・`idempotency`・`player.lock`）に入れる**（既定案どおり）。専用のグループ（`player.lock` なし）は作らない | 認証後の API は全て POST で、`auth.token` を通すグループは 1 つ（規約）。`player.lock` は読み取りでも掛かる事実を受け入れる。代償: 同じプレイヤーの別リクエスト（例: 長い login）が処理中だと、`list` は最大 5 秒待ち、取れなければ 409 になりうる。クライアントは 409 をエラー表示＋再試行にする（F8 の「通信失敗」と同じ扱い。S4）。`player.lock` を外す案は、他の `*/list` との一貫性を崩すので採らない |
| N11 | **`list` に冪等キーは付けない。クライアントは `X-Unique-Request-Identifier` を送ってはならない**（S4 への申し送り） | キーを付けると 2xx の応答が 24 時間保存され、同じキーの再送には**古い一覧**が返る（上の事実）。公開期間の変更をすぐ反映する（N8）意図に反する。キーを付けなければ素通りで、毎回 DB から読む。mailbox の `list` と同じ扱い（mailbox の api.md 2 節）。**クライアントがキーを付けない・または毎回新しいキーを作る、ことの確認は S4**（クライアントの HTTP 層が全 POST に自動でキーを付けないか。`api_client.gd` が呼び出し元の渡したキーだけを付けることは読んだが、`list` の呼び出し側は未実装） |
| N12 | **login は既存の扱いのまま**。冪等キー・`player.lock`・トランザクションを変えない | login のクライアントは毎回キーを付ける（クライアントの `LoginUseCase` に「X-Unique-Request-Identifier に必ず付ける（D6）」とある。読んだ）。**同じキーの login の再送には、保存済みの応答（古い `information_list` を含む）が返る**（最大 24 時間。通信失敗後の再送のときだけ。クライアントは成功したらキーを捨てる）。再送で一覧が古くても害は小さい（公開中の一覧が数秒〜数分古い程度。未読バッジの出る・出ないが 1 回ずれる程度）。保存する応答が大きくなる（4.3 節の応答サイズ）ことは受け入れる |
| N12 | **login の失敗の扱い（リスク。人の確認が強く要る）**: お知らせの読み取りが例外になったら login も失敗させる（握りつぶして空の一覧にしない）（仮置き） | `HomeUseCase` の `executeWithTransaction` が巻き戻り、**ログインボーナスの配布も取り消される。お知らせの障害（`sys_information` のテーブル未作成・列の不整合など）で、全員が login できなくなる**。sys 全体の障害なら login の他の処理も失敗するので差は小さいが、`sys_information` だけの不具合でも login が止まる。**代案**: お知らせの読み取りだけ例外を握りつぶし、ログを残して `information_list` を `[]` で返す（login は通る。代償: 一覧が空に見え、原因はログでしか分からない。トランザクション内で握りつぶしたときの sys 接続の状態は未確認で、S3 で確かめる）。既定は失敗させる案だが、どちらを取るかは人が決める（台帳の確認事項に載せる） |

### 2.3 その他の共通

| 項目 | 内容 |
| --- | --- |
| 言語 | `Accept-Language` は**効かない**（お知らせは日本語のみ。言語ごとの出し分けは対象外） |
| 認証なし | `auth.token` が 401（`{"error": string}`。`.claude/api.md` のエラー形式）で拒否する。S3 でテスト |
| メンテナンス中 | 503（`maintenance` ミドルウェア。`auth/login` も同じ） |
| `X-Master-Hash` | 古いと 200 に `X-Master-Update-Required: true`（全 API 共通。お知らせは何もしない） |
| 本番のエラーメッセージ | `message` が固定文言にマスクされる（共通） |
| 時刻 | 日時は `Y-m-d H:i:s` の文字列（UTC。タイムゾーン表記なし）。公開判定は サーバーの現在時刻（db.md 4 節） |

## 3. 一覧の 1 件（`information_list` の要素。2 つの応答で共通）

`SysInformation::toResponseArray()`（`SysAgreement::toResponseArray()` と同じ作り）が返す。

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| sys_information_id | int | 不可 | `sys_information.id`。端末の既読の鍵。`ResponseKeyNamingTest` の規約（ID のキーはテーブル名まで特定する。`sys_agreement_id` と同じ） |
| title | string | 不可 | 一覧のタイトル（日本語のみ） |
| category | string | 不可 | `important` / `event` / `gacha` / `maintenance` / `bug`。ラベルは返さない（クライアントが固定文字で出す。db.md 8 節の対応表）。未知の値をクライアントは汎用ラベルにする |
| url | string | 不可 | 本文の場所。`/` で始まる相対パス、または `http://`・`https://` の絶対 URL。クライアントが解決して認証なしで GET する（F3） |
| display_order | int | 不可 | 表示順の値（大きいほど先）。クライアントは並べ替えには使わない（サーバーの順のまま。値は参考） |
| start_at | string | 不可 | 公開開始（`Y-m-d H:i:s`・UTC）。画面の「公開日」に使う |
| end_at | string | **可** | 公開終了（`Y-m-d H:i:s`・UTC）。null = 無期限 |

- **本文は含めない**（F2）。`created_at`・`updated_at` も返さない。
- `category` の enum にない値の行は、そもそも一覧に出ない（db.md 2.1 節）ので、応答の `category` は常に 5 つのどれか。
- 項目名は `start_at` / `end_at`（db.md 2.1 節の判断。overview N10 が「`published_at` に揃える方向」とした点との差。仮置き。**戻し先**: 全体設計 N10 を直すか台帳の確認事項に載せる。Nexus 側の作業で、S2 のマージ後に台帳へ）。
- 配列のキーは `_list` で終える（`ResponseKeyNamingTest`。`information_list`）。

## 4. `POST /api/information/list` — 一覧の再取得

目的: 画面を開いたとき（ボタンを押したとき）の再取得用（Q5。仮置きの「再取得用に残す」）。主な取得は login の応答の `information_list`。

### 4.1 Post

**なし**。絞り込み・ページング・件数の入力は足さない（Q4）。`Request` は `rules()` が空の `ListRequest`（`App\Http\Requests\Information\ListRequest`。`LoginRequest` と同じ作り）。余計なキーを送られても無視する（検証しない）。

### 4.2 処理

1. 現在時刻（リクエスト時刻）を決める
2. カテゴリごとに公開中の上位 10 件を読む（5 クエリ。db.md 5 節）
3. 全件（最大 50）を集め、PHP で `display_order` 降順 → `start_at` 降順 → `id` 降順に並べる
4. `information_list` として返す

- トランザクションなし（読み取りのみ）。書き込み・ログなし。行ロックなし。
- **全体を 1 つに並べ直す理由（仮置き）**: クライアントは「返ってきた順で表示する」（overview 2 節）。一覧が平らに並ぶ画面でも、カテゴリで絞るタブでも、同じ応答で足りる（カテゴリで絞っても、その中の並びは Q6 のとおり）。カテゴリごとにまとめて返す案（`important` を先頭に固めるなど）は、平らな画面で「新しい順」にならないので採らない。Q6 を超えた仮置き（並びは人が指定していない）。**戻し先**: 台帳の確認事項 Q6 に、全体の並べ直しと `id` 降順を載せる。
- 並びの根拠は Q6（表示順の降順、同じなら公開開始の新しい順）。`id` の降順は、同点でも順が決まるように足した（Q6 を超えた仮置き。台帳の確認事項 Q6 に載せる。db.md 5.2 節）。

### 4.3 Response

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| information_list | array of object | 不可（0 件は `[]`） | 3 節の項目。最大 50 件。0 件は**空の配列** `[]`（PHP の空配列。mailbox の `unread_counts` のような「0 件のときだけ `[]` になるオブジェクト」ではなく、常に配列なので形は変わらない） |

応答の例（2 件）:

```json
{
  "information_list": [
    {
      "sys_information_id": 12,
      "title": "メンテナンスのお知らせ",
      "category": "maintenance",
      "url": "/information/2026-12-05-maintenance.html",
      "display_order": 100,
      "start_at": "2026-12-05 00:00:00",
      "end_at": "2026-12-12 00:00:00"
    },
    {
      "sys_information_id": 9,
      "title": "新機能のご案内",
      "category": "important",
      "url": "https://cdn.example.com/information/2026-11-20-features.html",
      "display_order": 0,
      "start_at": "2026-11-20 03:00:00",
      "end_at": null
    }
  ]
}
```

**応答サイズ**（login の応答に載る分も同じ。N12）: 最大 50 件。1 件は通常 200〜400 バイト程度（タイトルが短く URL が相対パスのとき）。日本語は Laravel の既定の `response()->json()` で `\uXXXX`（1 文字 6 バイト）にエスケープされる（`JSON_UNESCAPED_UNICODE` を付けない既定。`_BaseController::execute` が `response()->json($response->toArray())` を使うこと、から。読んだ。エスケープされる挙動は**実行して確かめていない**）。タイトルが最大の 255 文字・URL が最大の 500 文字でも、1 件は約 2 KB で、最大 50 件でも約 100 KB が上限。通常は約 10〜20 KB。**いずれも概算で、実測は未確認**（S3 で、録画用シーダーの 16 件の login 応答の大きさを測る）。login の応答は、冪等ミドルウェアが gzip で保存する（2.2 節）。

### 4.4 エラー

| 状況 | HTTP / `error_code` | 備考 |
| --- | --- | --- |
| 認証なし・トークン不正 | 401 `{"error": string}` | `auth.token`。S3 でテスト |
| メンテナンス中 | 503 | 共通 |
| 同じプレイヤーの別リクエストが処理中（5 秒待っても取れない） | 409・40900 | `player.lock`（2 節） |
| ロックの置き場に繋がらない | 503・50300 | 同上 |
| DB の読み取りの例外 | 500 | `_BaseController::handleException`（共通） |
| **業務エラー（HTTP 299）** | **無し** | 0 件は空の配列。公開中が無い・上限を超えた古いお知らせが出ない、はエラーにしない。**`GameErrorCode` に新しい値を足さない** |

### 4.5 冪等・排他

- 読み取りのみ。何度呼んでも、その時点の公開中の一覧が返るだけ（結果は時間で変わるが、副作用は無い）。冪等キーは付けない（2.2 節）。
- 書き込みの排他は要らない（行ロックなし）。`player.lock` は通る（2.2 節）。

## 5. login（`POST /api/auth/login`）の応答への追加

### 5.1 現行（読んだ）

- ルート: `Route::post('/auth/login', [AuthController::class, 'login'])`（`api/routes/api.php` L89。L86 のグループの中）。`AuthController::login(LoginRequest $request, HomeUseCase $useCase)` が `ApiSession::getSysPlayerId()` を渡して `HomeUseCase::handle($sysPlayerId)` を呼ぶ（`execute()` でラップ）。
- `HomeUseCase::handle` は `executeWithTransaction` の中で、ログインボーナスの配布・`last_login_at` の更新・所持データの読み取りをして、`HomeResponse` を返す。`#[DoesNotReturnUpdatedResources]`（全量を返す API のため）。
- `HomeResponse::toArray()` のキー（読んだ）: `sys_player`・`trx_unit_list`・`trx_item_list`・`trx_wallet_list`・`trx_diamond`・`trx_equipment_list`・`trx_stamina_list`・`login_bonus_list`・`login_bonus_calendar`・`vip_login_bonus_calendar`。

### 5.2 変更後

| 項目 | 内容 |
| --- | --- |
| 応答のキー | **`information_list`**（トップレベル。`vip_login_bonus_calendar` の次）。形は 3 節・4.3 節と同じ（要素の配列。0 件は `[]`） |
| 名前の根拠 | overview の仮の `information_list` 相当のまま確定。配列は `_list`（`ResponseKeyNamingTest`）。`agreement_list`・`login_bonus_list` と同じ流儀 |
| `HomeResponse` | コンストラクタに `array $informationList`（`SysInformation` の配列）を足す。`toArray()` に `'information_list' => array_map(fn ($information) => $information->toResponseArray(), $this->informationList)` を足す（`trx_item_list` と同じ書き方） |
| `HomeUseCase` | コンストラクタに `App\Domain\Information\Contracts\InformationListInterface` を足し、`handle()` の中の `HomeResponse` を作る前（カレンダーの読み取りの後でよい）に `$this->informationList->findPublishedList($now)` で読む。**他コンテキストの公開 API（`Contracts`）だけを使う**（`ModuleBoundaryTest` の規約。`LoginBonusCalendarInterface` と同じ作り。読んだ）。実装は `App\Domain\Information\Services\InformationListService`（`AppServiceProvider` で `bind`）。**Contract の docblock に呼ぶ時点の指針を書く**（`LoginBonusCalendarInterface` の流儀）: 「DB へは書かない。login から呼ぶときは、ログインボーナスの配布と `last_login_at` の更新の『後』に、同じトランザクションの中で呼ぶ」 |
| 読む場所 | `executeWithTransaction` の**中**（他の読み取りと同じ。読むだけで書かない。sys の接続のトランザクションに入る。読んだ限り他の sys の読み取りと同じ扱いで、問題の有無は S3 のテストで確かめる） |
| 読む時刻 | リクエスト時刻 `ApiSession::getNow()`（`HomeUseCase` が `$now = ApiSession::getNow()` を既に取っている。同じ値を渡す） |
| `POST /information/list` との共通化 | 一覧の取得は `InformationListService::findPublishedList()` に 1 つにまとめ、`HomeUseCase`（Contract 経由）と `information` の `ListUseCase` の両方から呼ぶ。2 つの応答で項目・並び・上限が食い違わない |
| `#[DoesNotReturnUpdatedResources]` | `HomeUseCase` は既に付いている。**`information` の `ListUseCase` には付けない**（mailbox の `ListUseCase` にそろえる）。この属性が要るのは「trx を更新するのに `updated_resources` を返さない」UseCase だけで、読み取りだけの UseCase は付けなくても例外にならない（`api/app/Domain/DoesNotReturnUpdatedResources.php` のコメント、`docs/api_resources.md`「新しい書き込み API を作るとき」。`api/app/Domain/Mailbox/UseCases/ListUseCase.php` に付いていないことを読んだ） |
| 冪等・排他 | login の既存のまま（2.2 節 N12） |
| 応答サイズ | 4.3 節。login の他のキーに比べ小さい（所持品の全量を返す応答に最大 50 件が増える） |

### 5.3 既存の記述・クライアントへの影響（N12。S4・後続に回す）

| 影響を受けるもの | 内容 | 扱い |
| --- | --- | --- |
| 既存クライアントの login 応答の読み方 | 新しいキーが増えるだけで、既存のキーは変わらない。クライアントが**未知のキーを無視する**かは**未確認**（`LoginRepository` の応答の読み方を S4 で確かめる） | S4 |
| `docs/api_resources.md` | `auth/login` は「現在値（全量）」を返す API と書いてある。`information_list` は 7 テーブル（`updated_resources` の対象）ではなく**運営のデータ**なので、7 テーブルの契約には影響しない。「読み取り API」の節に `information/list` の 1 行を足すとよい | S3（実装と同じ PR で直す。この PR では直さない） |
| `docs/design/title-to-home/api.md` 6 節（login） | login の応答の項目の表に `information_list` を足す。本文では「現在値の全量」「`login_bonus_list`」などを説明している（読んだ）が、足すかは要確認 | S3 の実装 PR（または別の `design-change`）。この PR では直さない |
| `docs/design/login-bonus-calendar/api.md` | login 応答の新キー（`login_bonus_calendar` 等）の記述。`information_list` は別の機能なので関係しない | 変更しない |
| home-player-info の設計（Nexus 側） | login 応答の記述への追記。お知らせのマージ後に `design-change`（台帳の「後続の作業」） | 全体設計側 |
| テスト | login の応答の形を固定するテストがあれば `information_list` を足す。`HomeSnapshotTest` は `updated_resources` の対象テーブルだけを検査する（読んだ限り。キーの全一覧の検査は見つけていない）。**他にキーの全一覧を検査するテストがあるかは未確認**（S3 で `login` の応答を検査するテストを全部流して確かめる） | S3 |

## 6. エラーコード

**新しい `GameErrorCode` は足さない**（業務エラーが無いため。4.4 節）。共通のコード（40900・50300・99999）だけ。

クライアントは、`list` の失敗（409・503・通信失敗）をエラーの文言と再試行にする（F8 の考え方。login で受け取った一覧は残す。S4）。login の失敗は既存の扱い（成功するまでホームへ進ませない。クライアントの設計 D4）。

## 7. 本文の取得（API ではない）

本文は**サーバーの API を通らない**静的ファイル。`GET {origin}{url}`（相対パスのとき）または `GET {url}`（絶対 URL）を、クライアントが**認証なし**で取得する（規約の `api/public/legal/` と同じ。F3）。`api/public/information/` の配信は新規ディレクトリなので、S3 で `curl` で確かめる（db.md 10.1 節。未確認）。Content-Type は `text/html`。秘密にしたい内容は置かない（overview 7 節）。許可タグの検査は S3 のテスト（11 節の方針）。

## 8. テストの方針（S3 向け）

テストは `api/tests/` に置く（機能テスト `Feature/Information/`、アーキテクチャ検査は既存のものが自動で効く）。テスト名は日本語、`#[Test]`、`RefreshMultipleDatabases` を使う（`HomeUseCaseTest` の流儀）。時刻は固定する（db.md 4 節。固定の仕組みは S3 で確かめる）。

**DB・Repository**
- 公開中の判定: `start_at` ちょうど（公開）／`start_at` の 1 秒前（非公開）／`end_at` ちょうど（非公開）／`end_at` の 1 秒前（公開）／`end_at` が NULL（公開・無期限）。
- カテゴリごとの上限: 1 カテゴリに公開中が 12 件あるとき、返るのは `display_order` 降順の上位 10 件で、11・12 件目は出ない。**他のカテゴリの件数に影響しない**（5 カテゴリそれぞれ最大 10 件）。
- 並び: `display_order` が同じなら `start_at` の新しい順、それも同じなら `id` の大きい順。全体の並び（カテゴリをまたぐ）が 4.2 節のとおり。
- enum にない `category` の行は出ない（エラーにならない）。
- 0 件のとき `information_list` が `[]`（`null`・オブジェクトではない）。
- キャッシュを通さない: 行を UPDATE（例: `end_at` を過去にする）した直後の `list` に反映される。

**API（`POST /api/information/list`）**
- 認証なしは 401。認証ありは 200 と `information_list`。
- 応答のキー・型・null（`end_at` が null のとき null。`sys_information_id` が int）。**本文（`body` など）が含まれない**。
- 冪等キーなしで通る。同じキーを付けると 2 回目は保存済みの応答（`X-Idempotency-Cache: HIT`）が返ることを**クライアント向けの注意として**確かめる（キーを付けない運用の根拠）。
- メンテナンス中は 503。`player.lock` が取れないとき 409（既存の middleware のテストに倣う）。

**login（`POST /api/auth/login`）**
- 応答に `information_list` が出る。`POST /information/list` の `information_list` と**同じ内容・同じ並び**（同じ時刻で）。
- 既存のキー（`sys_player`・`login_bonus_list`・`login_bonus_calendar`・`vip_login_bonus_calendar` ほか）が変わらない。既存の login のテスト（`HomeUseCaseTest`・`HomeSnapshotTest`・`LoginBonus/*`・`Recording/RecordingLoginBonusProgressTest`）が全て通る。
- 公開中が 0 件でも login が成功する（`information_list` が `[]`）。

**録画用シーダー**
- `RecordingInformationSeeder`: 20 行（db.md 10.1 節）が入り、流し直しても行数・`id` が変わらない。公開中は 16 件で、上限超過の 2 件・公開前・公開終了が出ない。`url` が `^/information/…\.html$`（または絶対 URL の 1 行）で、相対のものは `public_path()` に実在する。`RecordingResetSeeder` で `[REC]` の行が消える。本番環境（`production`）では動かない（例外）。

**本文の HTML（`api/public/information/`）**
- 規約の検査（`RecordingTermsHtmlTest` の許可タグ・属性の検査）と同じ内容を、`api/public/information/*.html` に向けて足す（同じテストを広げるか別に作るかは S3 で決める。overview 7 節）。許可タグ以外（`script`・`style`・`img`・`table`・`div`）を含まない。`<meta charset="utf-8">` がある。ファイル名が英数字・`.`・`-` だけ。

**構造**
- `NoFullTableSelectOnSysTest`・`ResponseKeyNamingTest`・`ResponseKeySnakeCaseTest`・`ModuleBoundaryTest`・`MigrationNameUniquenessTest`（shard のみ）が通る。
- `make check-quiet`（pint・PHPStan・全テスト）が通る。

## 9. 確かめた場所

| 事実 | 場所 |
| --- | --- |
| ルートのグループ・`/auth/login` の位置 | `api/routes/api.php`（L52 の外側グループ、L86 付近の認証つきグループ、L89） |
| ミドルウェアの別名 | `api/bootstrap/app.php`（`idempotency`・`player.lock`） |
| 冪等キーなし・GET は素通り、2xx のみ保存、24 時間 | `packages/nexus-core-security/src/Middleware/IdempotencyMiddleware.php` |
| `player.lock` は GET だけ除外、待ち 5 秒・409・503 | `api/app/Http/Middleware/LockPlayerRequest.php`、`docs/player_request_lock.md` |
| login は `HomeUseCase` を呼び、`HomeResponse` を返す | `api/app/Http/Controllers/AuthController.php`、`api/app/Domain/Login/UseCases/HomeUseCase.php`、`api/app/Domain/Login/Responses/HomeResponse.php` |
| `LoginRequest` は入力なし | `api/app/Http/Requests/Auth/LoginRequest.php` |
| 他コンテキストの公開 API は `Contracts` | `api/app/Domain/LoginBonus/Contracts/LoginBonusCalendarInterface.php`、`api/tests/Architecture/ModuleBoundaryTest.php` |
| 規約の一覧の応答の作り | `api/app/Domain/Agreement/Responses/PendingResponse.php`、`api/app/Models/Sys/SysAgreement.php`（`toResponseArray`） |
| 応答の JSON 化 | `api/app/Http/Controllers/_BaseController.php`（`execute`） |
| Response のキーの規約 | `api/tests/Architecture/ResponseKeyNamingTest.php`、`ResponseKeySnakeCaseTest.php`、`.claude/api.md` |
| `updated_resources` の返し方 | `docs/api_resources.md` |
| login のクライアントが冪等キーを必ず付ける | クライアント `contexts/login/domain/use_cases/login_use_case.gd`（冒頭のコメント） |
| mailbox の `list` の通り方（冪等キーなし） | `docs/design/mailbox/api.md` 2・4 節 |

**未確認**（確かめる段階）: 応答サイズの実測・`\uXXXX` エスケープ（S3）／クライアントが未知のキーを無視するか・`list` に冪等キーを付けない実装（S4）／login の応答の形を固定する他のテスト（S3）／sys の接続のトランザクション内の読み取りで問題が出ないこと（S3）。
