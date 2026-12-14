# メールボックス API 設計（S2）

機能 `mailbox` のサーバーの API 設計。既に実装済みの 5 API（`/mailbox/list`・`/open`・`/receive`・`/receive_all`・`/lock`）を**実装を正として**表にし、今回の変更 C1〜C5 を「現行」と「変更後」に分けて書く。新しい API は足さない。

- 要件: `Nexus/docs/requirements/mailbox.md`（**仕様の正本**。F / Q の節記号で指す）、全体設計: `Nexus/docs/design/mailbox/overview.md`（C1〜C6・D1〜D4・N1〜N10 はそこの記号）
- DB: [db.md](db.md)、シーケンス: [sequence.md](sequence.md)
- 形式（HTTP 299 + `error_code`、`updated_resources`）は `.claude/api.md`・`docs/api/guides/api_resources.md`
- 凡例: 「読んだ」= コードを読んだだけ。「実行」= テスト用 DB に対する一時的な Feature テストで確かめた（確認後に削除済み。リポジトリに残していない）。「未確認」= どちらもしていない。「仮置き（人の確認待ち）」= AI が既定案で決めたもので、人の決定ではない。サーバーは main `6e16e3f5`。

## 1. 結論

| 項目 | 内容 |
| --- | --- |
| API | 5 つ。すべて `POST`・認証必須（`auth.token` → `idempotency` → `player.lock`。`api/routes/api.php`）。URL とメソッドは変えない |
| 変更 | 項目（キー）の追加・削除は無い。変わるのは**拒否の種類**（C1・C2。MAILBOX_EXPIRED の新設を含む）、**付与失敗時の扱い**（C3）、**重複 ID の扱い**（C4）、**一覧の `amount` の値**（C5。仮置き（人の確認待ち）） |
| 新しいエラー | `MAILBOX_EXPIRED = 20005`（仮置き（人の確認待ち）。番号は既存の 20001〜20004 の次） |
| 実行で確かめた現行の挙動 | Q10 再現した／Q4 再現した（条件つき）／Q1・Q3 再現した（3 節） |
| スキーマ | 変更なし（db.md） |

## 2. 共通

| 項目 | 内容 |
| --- | --- |
| ミドルウェア | `maintenance` → `platform`（`X-Platform` 必須）→ `master.version` → `auth.token` → `idempotency` → `player.lock`。メンテ中は 503。`X-Master-Hash` が古いと 200 に `X-Master-Update-Required: true`（共通） |
| 言語 | `Accept-Language`（`ResolveLanguage`）。`list` の `title`・`body` にだけ効く。該当言語の文言が無ければ既定言語（`config('language.default')`）、それも無ければ空文字（読んだ） |
| 冪等キー | ヘッダー `X-Unique-Request-Identifier`。書き込み系（`open`・`receive`・`receive_all`・`lock`）はクライアントが毎回付ける。再送には保存済みの応答（業務エラー 299 も）が 24 時間返る。`list` には付けない（付けなくても通る。`.claude/api.md`） |
| 排他 | `player.lock`。同じプレイヤーの別リクエストが処理中なら最大 5 秒待ち、取れなければ 409（40900）。ロック基盤の不達は 503（50300） |
| エラー | 業務エラーは HTTP 299 `{error_code, message}`。入力の検証エラーは 422（Laravel 標準）。本番では `message` が固定文言にマスクされる |
| 時刻 | 日時は `'Y-m-d H:i:s'` の文字列（サーバーの時刻。`ClockUtility`）。null のものは null |
| 本人確認 | `sys_player_id` は受け取らない（認証から決まる）。他人のメール・存在しないメールは区別せず MAILBOX_NOT_FOUND |

### エラーコード（20001〜）

| 定数 | コード | メッセージ（現行 / 案） | 状態 |
| --- | --- | --- | --- |
| MAILBOX_NOT_FOUND | 20001 | `Mailbox not found`（一括は `No mailbox to receive`） | 現行。**変更後は削除済みも含む**（C2） |
| MAILBOX_ALREADY_RECEIVED | 20002 | `Mailbox already received` | 現行 |
| MAILBOX_NOT_OPENED | 20003 | - | 定義のみ。どこからも投げない（読んだ。今回も使わない） |
| MAILBOX_ALREADY_DELETED | 20004 | `Mailbox already deleted` | 現行。`lock` だけが使う（削除済みのメールをロックしようとしたとき） |
| **MAILBOX_EXPIRED** | **20005** | `Mailbox expired` | **新設（C1）**。仮置き（人の確認待ち）。`receive` だけが投げる |
| MASTER_DATA_NOT_FOUND | InfraErrorCode | `Unknown mailbox content type: ...` | 現行。未知の種別（D3。実質到達しない） |
| INTERNAL_ERROR | 99999 | `Failed to deliver mailbox content(s)` | 現行は「付与件数 0」のときだけ。**変更後は付与の失敗が 1 件でもあれば**（C3） |
| VALIDATION_FAILED 相当 | 422 | Laravel 標準 | 入力の検証 |
| （共通）409 / 503 | 40900 / 50300 | | 共通 |

クライアントは `error_code` で分類する（N2）。MAILBOX_EXPIRED は「期限が切れています」（Q8 の既定案）、MAILBOX_NOT_FOUND は「メールが見つかりません」相当、MAILBOX_ALREADY_RECEIVED は「受け取り済み」。`receive_all`（ID 指定なし）の MAILBOX_NOT_FOUND は「受け取るものがありません」（F12）。

## 3. 実行で確かめた現行の挙動（Q1・Q3・Q4・Q10・Q9・D1・D4）

一時的な Feature テスト（`docker compose exec -T api-php php artisan test --filter=...`。テスト用 DB `nexus-testing-*` に対して実行。UseCase を直接呼び、`QueryManager` を flush して DB を確認）の結果。テストは削除済み。**HTTP 経由ではなく UseCase 経由**なので、ミドルウェア（冪等・`player.lock`）は通していない。

| 確認 | 条件 | 結果 |
| --- | --- | --- |
| **Q10 重複 ID** | `gold` 100 の添付つきメール 1 通を `receive_all(trx_mailbox_ids=[id, id])` | **再現した**。`total_count = 2`・`received_trx_mailbox_id_list = [id, id]`・`delivery_content_list` が 2 件・ウォレットの gold が **200**（二重付与）。`skipped_count = 0` |
| Q10 の補足（D4） | **添付なし**のメールを `[id, id]` | 二重にならない（`total_count = 1`・ID は 1 件）。ループの中で受け取り済みにして、同じモデル（キャッシュ）を 2 回目に見て飛ばすため。**添付ありのときだけ**、受け取り済みにするのがループの後なので二重になる |
| D4 添付なしを ID 指定 | 添付なし 1 通を `[id]` | `total_count = 1`・ID 1 件・`received_at` に値あり。ループの中と後の 2 回、受け取り済みにしている（コードの読み）が、観測できる実害は無かった（`received_at` が同じ秒で上書きされるだけに見える。秒をまたいだ場合は未確認） |
| **Q4 付与の失敗（付与側が例外を投げる）** | `ItemGranterInterface` を、例外を投げる実装に差し替え（テスト用の注入）。メールは `item` ＋ `gold` | **再現した**。`receive` は成功し `is_received = true`・DB も受け取り済み。`received_content_list` には失敗した `item` も入る。gold だけ付与された。**付与の共通処理（`ResourceDeliveryService::execDeliveryIteration`）がハンドラの例外を握りつぶし、そのコンテンツを「配送完了」にして `failure_reason = none` のまま集計に載せる**（読んだ）。ログは `error` に 1 行出るだけ |
| Q4（ハンドラが無い種別） | `custom`（ResourceType::CUSTOM にハンドラが登録されていない）だけのメールを `receive` | INTERNAL_ERROR（付与件数 0）。DB は受け取り済みにならない（ロールバック）。**これは現行の `ReceiveUseCase` が `getTotalCount() === 0` だけを見ていることの帰結**で、ハンドラ無しを検知しているわけではない（下の `gold` との混在で落ちることが示す） |
| Q4（ハンドラが無い種別＋他の添付） | `custom` ＋ `gold` | **再現した**。成功し受け取り済み。gold は付与されるが `custom` は付与されず、`received_content_list` には `custom` も載る（件数は 0 でないので内部エラーにならない） |
| Q4（実在しない ID） | `item` / `unit` の存在しない mst ID | **付与は失敗しない**（例外を投げない）。`trx_item` に当該 ID の行が作られ、`unit` も `updated_resources.trx_unit_list` に載る。つまり**実データの不備（マスターに無い ID）では Q4 は起きない**が、メールを作る側の検証が無い（対象外。Q11）。**自然に付与ハンドラが例外を投げる条件は、今回は見つけられなかった**（未確認） |
| **Q1 期限切れの単体受け取り** | `expires_at` が昨日・`is_delete = 0` | **再現した**。`receive` が成功（`is_received = true`・gold 付与）。同じ期限切れメールを `receive_all(ids)` で指定すると `total_count = 0`・`skipped_count = 1`（飛ばす） |
| **Q3 削除済み** | `is_delete = 1` | **再現した**。`receive` が成功し付与される。`open` も成功（`is_opened = 1` に更新）。`receive_all(ids=[削除済み])` も `total_count = 1`・`skipped_count = 0` で付与される（検査なし） |
| Q9 `is_opened` と `is_unread` | 一覧を取得 → `open` → 一覧 | 未読: `is_opened = false`・`is_unread = true`。`open` 後: `true`・`false`・`read_at` あり。**受け取りだけ（`open` なし）**: `is_received = true` でも `is_opened = false`・`is_unread = true` のまま。**`open` を呼べば 2 つは常に一致する**（`read_at` と `is_opened` を同じ処理で書く）が、`open` を呼ばない経路（受け取りだけ）では両方とも未読のまま。食い違う経路は見つからなかった |
| D1 一覧の数量 | `content_quantity = 10`・`amount = 3` | 一覧の `amount` は **3**（生の `amount`）。実際の付与量は 30（`receive`）。食い違いを再現した |
| D3 未知の種別 | `mst_mailbox_content` に `foo`・`diamond` を挿入 | どちらも `Data truncated for column 'content_type'` で拒否（ENUM）。未知の種別は DB に入らない |
| 空の一覧の形 | メール 0 件で `list` | `{"mailbox_list":[],"unread_counts":[],"total_unread":0}`。**`unread_counts` が 0 件のとき JSON の空配列 `[]`**（PHP の空配列。0 件でないときはカテゴリ名をキーにしたオブジェクト）。クライアントは両方の形を受ける（食い違い D6。5 節） |

## 4. `POST /api/mailbox/list` — 一覧と未読数

### 4.1 Post

| 項目 | 型 | 必須 | 検証 | 説明 |
| --- | --- | --- | --- | --- |
| category | string | 任意 | `nullable`・`Category::all()` のどれか（system / battle / alliance / friend / trade / reward / personal） | 絞り込み。範囲外は 422 |
| priority | string | 任意 | `nullable`・normal / important / urgent | 同上 |
| only_unread | bool | 任意 | `nullable`・`boolean`（true/false/1/0/"1"/"0"） | 既読日時（`read_at`）が無いものだけ。省略は false |
| only_locked | bool | 任意 | `nullable`・`boolean` | `is_protected = true` のものだけ。省略は false |

`category`・`priority` はマスター側の値なので、サーバーは `mst_mailbox` から該当 ID を先に引いて `trx_mailbox` を `whereIn` で絞る（別 DB のため JOIN しない）。

### 4.2 処理

自分宛て・`is_delete = 0`・期限内（`expires_at` が NULL か未来）の行を全件読み、優先度（urgent → important → normal。マスターが引けないものは normal 扱い）→ 作成日時の新しい順に並べる（PHP 側）。受け取り済みも返す。ページングなし。リレーション（`mstMailbox.contentCollection`・`trxPlayer`）はまとめて読む（1 通ごとに読まない）。メッセージの文言（title・body）は、マスターのキャッシュ（`MstMessageRepository`。リクエストの言語の行を JOIN して親と一緒にキャッシュ。無ければ既定言語）から引く。トランザクションなし（読み取りのみ）。書き込み・`updated_resources` なし。冪等キーは付けないが、`player.lock` は通る（行ロックは使わない）。

### 4.3 Response

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| mailbox_list | array of object | 不可（0 件は `[]`） | メール。順序はサーバーが決めた順 |
| unread_counts | object（0 件のときは `[]`） | 不可 | カテゴリ名 → 未読数。**未読が 0 のカテゴリのキーは無い**。絞り込みの影響を受けない（自分宛て・未削除・期限内・`read_at` が NULL の全体） |
| total_unread | int | 不可 | `unread_counts` の合計 |

`mailbox_list` の要素:

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| trx_mailbox_id | int | 不可 | `trx_mailbox.id` |
| mst_mailbox_id | string | 不可 | |
| title / body | string | 不可 | テンプレート展開済み。文言が無ければ空文字 |
| category / category_label / category_icon | string | **可**（マスターが引けないとき） | 値・日本語ラベル・絵文字 |
| priority / priority_label / priority_color / priority_icon | string | 可（同上） | |
| sender_type / sender_type_label | string | 可（同上） | |
| sender_id | string | 可 | 現状常に null（書く処理が無い） |
| sender_name | string | 可 | 現状 null になりうる（書く処理が無い） |
| icon_url | string | 可 | |
| is_opened / is_received / is_protected | bool | 不可 | |
| is_expired | bool | 不可 | 一覧は期限内だけ返すので、変更後（C1。期限判定を `isExpired()` に統一し、一覧の SQL を `>=` にする）は常に false。現行は境界の 1 秒（db.md 4 節）を除き常に false |
| is_unread | bool | 不可 | `read_at` が NULL（Q9。クライアントはこれを使う） |
| expires_at / read_at / received_at | string | 可 | |
| created_at | string | 不可 | |
| content_list | array | 不可（添付なしは `[]`） | 添付。下表 |
| has_content | bool | 不可 | `content_list` が 1 件以上 |

`content_list` の要素: `content_type`（string。12 種）、`content_type_label`（string。未知の種別は種別そのもの）、`content_type_icon`（string。未知の種別は空文字）、`content_mst_id`（string）、`amount`（int。**変更後は付与量**。下の C5）、`rarity`（string・null 可。C / UC / R / SR / SSR / UR）、`is_highlight`（bool）、`sort_desc`（int。サーバーは並べ替えに使っていない。db.md D8）。

### 4.4 変更 C5（D1・N1。仮置き（人の確認待ち））

| | 現行（実行で確認） | 変更後 |
| --- | --- | --- |
| `content_list[].amount` | 生の `amount`（回数）。`content_quantity` は返さない。`content_quantity = 10`・`amount = 3` で 3 | **`content_quantity × amount`（付与量）**（`MstMailboxContent::getTotalQuantity()`）。上の例なら 30。`receive`・`receive_all` の `amount` と同じ値になる |
| 項目の追加・削除 | - | なし（キーは同じ。値だけ変わる） |
| 影響 | - | `content_quantity = 1` のメール（実データ・既存テストの多く）は値が変わらない。人の確認が取れなければ現行のまま（クライアントは数量を受け取り結果の応答で確定する。overview N1 の別案） |

## 5. `POST /api/mailbox/open` — 既読

### 5.1 Post

| 項目 | 型 | 必須 | 検証 | 説明 |
| --- | --- | --- | --- | --- |
| trx_mailbox_id | int | 必須 | `required`・`integer` | 対象のメール |

### 5.2 Response

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| trx_mailbox_id | int | 不可 | 渡された値 |
| is_opened | bool | 不可 | 常に true |

`updated_resources` は返さない（`docs/api/guides/api_resources.md`）。

### 5.3 現行と変更後

| | 現行（読んだ。Q3 は実行で確認） | 変更後（C2） |
| --- | --- | --- |
| 読み方 | `selectById`（行ロックなし） | `selectByIdForUpdate`（`FOR UPDATE`。N7 の既定案。仮置き（人の確認待ち）） |
| 判定の順 | ① 行が無い・他人 → MAILBOX_NOT_FOUND ② 既読なら何もしない（成功） ③ 既読にする（`is_opened = 1`・`read_at` を初回だけ記録） | ① 行が無い・他人・**論理削除済み** → MAILBOX_NOT_FOUND ② 既読なら何もしない ③ 既読にする |
| 削除済み | 通る（`is_opened` を更新する。実行で確認） | MAILBOX_NOT_FOUND |
| 期限切れ・受け取り済み | 通る（既読にできる） | 変更なし（通る。要件の表どおり） |

冪等: 同じ内容の再実行は結果が変わらない（既読済みは何もしない）。冪等キーも付ける。トランザクション: 1 つ。

## 6. `POST /api/mailbox/receive` — 単体受け取り

### 6.1 Post

| 項目 | 型 | 必須 | 検証 | 説明 |
| --- | --- | --- | --- | --- |
| trx_mailbox_id | int | 必須 | `required`・`integer` | 対象のメール |

### 6.2 Response

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| trx_mailbox_id | int | 不可 | |
| is_received | bool | 不可 | 常に true |
| received_content_list | array | 不可（添付なしは `[]`） | 要素 `type`（string。ResourceType の値）・`id`（string）・`amount`（int。**付与量 = `content_quantity × amount`**） |
| updated_resources | object | 不可（変化が無いと `[]`） | 付与で変わった所持データ。キーは変わった表だけ（`trx_wallet_list`・`trx_item_list`・`trx_unit_list`・`trx_equipment_list`・`trx_stamina_list`・`trx_diamond`・`sys_player` など。`docs/api/guides/api_resources.md`）。**受け取ったメール自体（`trx_mailbox_list`）は載らない**（既存テストで確認）。添付なしのメールを受け取ったときは `[]` |

`received_content_list` は「付与しようとしたもの」をそのまま返す（読んだ。実行でも確認: 失敗した添付も入っていた）。変更後は、全件の付与が成功したときだけ応答が返るので、「付与したもの」と一致する（C3）。

### 6.3 現行と変更後

| | 現行 | 変更後 |
| --- | --- | --- |
| 読み方 | `selectById`（行ロックなし） | `selectByIdForUpdate`（`FOR UPDATE`。N7 の既定案） |
| 判定の順 | ① 行が無い・他人 → NOT_FOUND ② 受け取り済み → ALREADY_RECEIVED ③ 添付を ResourceType に変換（未知の種別は MASTER_DATA_NOT_FOUND）④ 付与 ⑤ 付与件数 0 → INTERNAL_ERROR ⑥ 受け取り済みにして `received_at` を記録 | ① 行が無い・他人・**論理削除済み** → MAILBOX_NOT_FOUND（C2）② 受け取り済み → MAILBOX_ALREADY_RECEIVED ③ **期限切れ → MAILBOX_EXPIRED（C1）** ④ 添付を変換 ⑤ 付与 ⑥ **付与の失敗が 1 件でもあれば INTERNAL_ERROR（C3）** ⑦ 受け取り済みにして `received_at` を記録 |
| 判定の順（②と③） | - | 受け取り済みを先に見る（受け取り済みで期限切れのメールは「受け取り済み」と返す方が正確）。仮置き（人の確認待ち） |
| 期限切れ | 通る（付与される。実行で確認） | MAILBOX_EXPIRED（判定は `isExpired()` に統一。6.3.1）。`expires_at` が NULL（無期限）は期限切れでない。バッチがまだ削除していなくても拒否する |
| 削除済み | 通る（実行で確認） | MAILBOX_NOT_FOUND |
| 付与の失敗 | 握りつぶされる（下の 6.4） | 全体を失敗にする（INTERNAL_ERROR。付与・受け取り済みの更新はすべてロールバック） |
| 添付なし | 付与なしで受け取り済み（F8） | 変更なし |
| 未知の種別 | MASTER_DATA_NOT_FOUND（D3。実質到達しない） | 変更なし |

冪等: 同じ冪等キーの再送は保存済みの応答（成功・業務エラーとも）を返す。キーが違う再実行（再試行のつもりで新しいキーを付けた）は、成功済みなら MAILBOX_ALREADY_RECEIVED。トランザクション: 付与と受け取り済みの更新を 1 つのトランザクションで行う。

### 6.3.1 C1 の期限の判定（境界。仮置き（人の確認待ち））

**期限の判定は `isExpired()`（`expires_at` が NULL なら期限内、そうでなければ `expires_at < 現在` を期限切れ）に統一する。** 現行は、一覧・未読数の SQL が `expires_at > 現在` を期限内とするため、`expires_at` がちょうど現在と同じ秒のときだけ「一覧には出ないが `isExpired()` は偽」になる（db.md 4 節）。変更後は、一覧・未読数の SQL 側を `expires_at >= 現在`（NULL か現在以降を期限内）に揃える（`TrxMailboxRepository::selectByPlayerId`・`countUnreadByCategory`。S3 の小さな変更。キーの追加は無い）。これで一覧・`receive`・`receive_all`・バッチの最終判定（`isExpired()`）が同じ境界になる。バッチの候補の SQL（`expires_at <= 現在`）は絞り込みで、最終判定は再判定の `isExpired()` なので変えない。

### 6.3.2 S3 向けの注意（エラーコードの追加先）

`MAILBOX_EXPIRED = 20005` は `api/app/Exceptions/GameErrorCode.php` の `MAILBOX_ALREADY_DELETED` の次に追加する。エラーコードの一覧を書いた docs（`.claude/architecture.md` のコード体系など）と、エラーコードを検査するテスト（`MailboxEndpointTest` など）も同時に更新する（対象のファイルは S3 で grep して洗う。未確認）。

### 6.4 C3: 付与の失敗の扱い（Q4。仮置き（人の確認待ち）の方式）

原因（読んだ・実行で確認）: `ResourceDeliveryService::execDeliveryIteration` が、(a) ハンドラの例外を `catch` して `markAsSendComplete()` だけ行い、失敗理由を設定しない、(b) ハンドラが登録されていない種別（`custom` など）を警告ログだけで飛ばし、集計に載せない。メール側は「集計の件数が 0」のときだけ失敗とするので、**一部の失敗は見えない**。

変更後の方針（既定案「1 件でも失敗すれば全体を失敗にする」に沿う）:

| 項目 | 内容 |
| --- | --- |
| 検知 (a) ハンドラの例外 | 配送の共通処理に、「ハンドラの例外を呼び出し元へ投げ直す」動作を**メール側の呼び出しだけが選べる**形で足す（`ResourceDeliveryPolicy` のフラグ。既定は現行の握りつぶしのままにして、ログインボーナスなど他の呼び出しの挙動を変えない） |
| 検知 (b) ハンドラが無い種別・取りこぼし（**照合の単位は件数ではなく `unique_id`**。仮置き（人の確認待ち）） | メール側の UseCase が、添付ごとに `ResourceDeliveryContent::fromResource($resource)` を自分で作り、**その `getUniqueId()` を控えて**から `ResourceDeliveryService::addContents()` に渡す（現行の `addResources()` は内部で内容を作るので `unique_id` が呼び出し側から見えない。`addContents` は既存の public メソッドで、共通処理の変更は要らない）。`deliver()` の後、**控えた `unique_id` のうち `ResourceDeliverySummary::getContents()` に載っていないものが 1 つでもあれば INTERNAL_ERROR**。`execDeliveryIteration` はハンドラの無い種別を `continue` で飛ばして集計に載せず、載ったものの `unique_id` は変わらない（`convertTo` は同じ内容の中身を置き換えるだけ）ので、この照合でハンドラ無し・取りこぼしを検出できる（コードの読み。S3 のテストで確かめる） |
| 件数照合を使わない理由 | `ResourceDeliveryManager::addContent` は `isValid()` が偽（数量 0 以下）の内容を**黙って捨てる**（`content_quantity`・`amount` は unsigned で 0 を取れる）。`execDelivery` は最大 2 周し、連鎖で追加された内容も `ResourceDeliverySummary::merge` で集計に入るので件数は増えうる。件数の比較は、数量 0 で誤検知し、連鎖で見逃す。なお `unique_id` 照合は**ハンドラの例外を検知しない**（例外は集計に載る）。例外は (a) のポリシーのフラグで別に扱う。`failure_reason`（所持上限など）が付いた内容は集計に載るので `unique_id` 照合を通る（この扱いは今回は変えない）。`unique_id` なら、前者は下の「数量 0」で先に除き、後者は**連鎖で増えた内容は照合の対象外**（控えた `unique_id` だけを見る）にできる |
| 数量 0 以下の添付（現行から変わる点） | 現行: 付与量 `content_quantity × amount` が 0 の添付は、`received_content_list`・`delivery_content_list` には載るが、配送の入口で黙って捨てられる。そのメールの添付が 0 数量だけだと「集計の件数 0」で INTERNAL_ERROR になるはず（コードの読み。実行は未確認）。変更後: **付与量 0 の添付は付与の対象から除く**（`addContents` に渡さず、`received_content_list`・`delivery_content_list` にも載せない）。除いた結果、付与する添付が 0 件のメールは「添付なし」と同じく付与なしで受け取り済みになる（INTERNAL_ERROR にしない）。仮置き（人の確認待ち）。0 数量を作るのは作る側の不備だが、受け取り側は止めない |
| 結果 | INTERNAL_ERROR（99999）。`executeWithTransaction` がロールバックするので、付与も受け取り済みも残らない。`updated_resources` も返さない |
| 範囲 | `receive`・`receive_all` の両方 |
| 他機能への影響 | 既定のポリシーは変えないので無し。ポリシーに足すフラグの形と、`custom` に対して配送ハンドラを足すか（足さない前提。メールの `custom` 添付は受け取れない扱い）は S3 で決める。**`custom` を受け取れるようにするかは人の確認待ち**（現行は単独なら失敗、他と混ざると黙って落ちる）。単体 `receive` は受け取れない種別を含むと INTERNAL_ERROR のまま。**一括受け取り（`receive_all`）は、受け取れないメールを対象から外すので C3 の全体失敗にならない**（7.5 節。MB-U1） |
| 再現できていない点 | 実在するハンドラが自然に例外を投げる条件は見つけられていない（3 節）。テストは付与側を差し替えて例外を投げさせて確かめる（S3） |
| 所持上限（Q2） | 今回は現状のまま。上限超過はハンドラが例外を投げず `failure_reason` で表すだけの設計で、今回のフラグはこれを失敗にしない |

## 7. `POST /api/mailbox/receive_all` — 一括受け取り

### 7.1 Post

| 項目 | 型 | 必須 | 検証 | 説明 |
| --- | --- | --- | --- | --- |
| trx_mailbox_ids | array of int | 任意 | `nullable`・`array`・`max:100`（`ReceiveAllRequest::MAX_TRX_MAILBOX_IDS`）・要素は `integer`・`min:1`（`distinct` は無い。重複はユースケースで 1 件に畳む） | 無い・空配列なら「ID 指定なし」 |
| category | string | 任意 | `nullable`・`Category::all()` のどれか | **ID 指定なしのときだけ**絞り込みに使う。ID 指定では使われない |

クライアントは **ID 指定なしだけ**を使う（overview N5）。そのため C4 の影響を受けないが、API としては両方を設計する。

### 7.2 Response

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| received_trx_mailbox_id_list | array of int | 不可 | 受け取れたメールの ID（添付なしも含む）。変更後は重複しない |
| total_count | int | 不可 | 受け取れた件数 |
| skipped_count | int | 不可 | 飛ばした件数。ID 指定: 受け取り済み・期限切れ・**受け取れないメール**。ID 指定なし: **受け取れないメール**（未受け取り・期限内・カテゴリ内のうち外した分。7.5 節。現行は常に 0 だった。数えるのは仮置き（人の確認待ち）） |
| updated_resources | object | 不可（`[]` あり） | `receive` と同じ |
| delivery_content_list | array | **キーごと無し**（添付が 1 件も無いと含まれない） | 要素 `type`・`id`・`amount`（付与量）。**メールごと・添付ごとに 1 件**（同じ種別・ID を合算しない） |
| delivery_summary | object | キーごと無し（同上） | `total_count`（int）と `result_list`（配送結果。要素は `unique_id`・`resource`・`status`・`conversion_reason`・`failure_reason`・`original_resource`・`before_amount`・`after_amount`） |

`delivery_summary.result_list` の `before_amount`・`after_amount` は、実行では 0 のままだった（現行は埋めていない。**値を当てにしない**。実行で確認）。

### 7.3 現行と変更後

| | 現行 | 変更後 |
| --- | --- | --- |
| 対象の取り方（ID 指定） | 指定 ID ごとに `selectById`。重複を除かない。他人・存在しない行は黙って外す。**論理削除済みも対象になる** | **重複を排除**（`array_unique`。最初に出た順を保つ。重複は 422 にせず許す。C4）。**行ロックは ID の昇順**で `selectByIdForUpdate` する（同じプレイヤーは `player.lock` で直列、バッチは 1 行ずつなのでデッドロックは起きないが、順序を固定しておく）。**処理順と応答の並び（`received_trx_mailbox_id_list`・`delivery_content_list`）は、重複排除後の「リクエストでの出現順」**（現行もリクエスト順。昇順にはしない。ロック順と処理順は別。仮置き（人の確認待ち）。ID 指定なしは一覧と同じ順＝優先度 → 作成日時の新しい順）。他人・存在しない・**論理削除済み**は黙って対象から外す（C2） |
| 対象の取り方（ID 指定なし） | 自分の・未削除・期限内のメールを一覧と同じ条件で読み、未受け取りだけに絞る（`category` 可） | 変更なし（行ロックなし。期限内の行だけを読むので、バッチが書く行（期限切れ）と重ならない。境界の 1 秒の窓があっても、バッチは `is_delete` だけ・本処理は `is_received` 等だけを書く（変わった列だけ UPDATE）ので巻き戻らない） |
| 空のとき | 対象が 0 件 → MAILBOX_NOT_FOUND（`No mailbox to receive`） | 変更なし。削除済みを除いた結果が空のときも同じ。**ID 指定なしは、受け取れないメールを外した後の対象が 0 件でも MAILBOX_NOT_FOUND**（クライアントの「受け取るものがありません」。外した分は受け取り済みにならない） |
| 飛ばす | 受け取り済み・期限切れを `skipped_count` に数えて飛ばす | 受け取り済み・期限切れに加え、**受け取れないメール（7.5 節）も `skipped_count` に数えて飛ばす**（受け取り済みにしない。重複排除後の件数で数える） |
| 受け取り済みの反映 | **添付なしは**ループ内で、**添付ありはループの後**で `is_received` を立てる（そのため 2 回目の同じ ID が未受け取りに見える。実行で確認）。添付なしはさらにループの後でもう一度立てる（D4） | **受け取るたびにその場で**受け取り済みにする（ループ内のみ。ループ後の再実行は廃止。C4・D4）。同じ ID が万一残っても 2 回目は飛ばされる（二重防止の保険） |
| 付与 | 全メールの添付を集約して 1 回 `deliver`。付与件数 0 のときだけ INTERNAL_ERROR | 受け取れないメールを外したうえで 1 回 `deliver`。数量 0 の添付は除く。**失敗（ハンドラの例外、控えた `unique_id` の取りこぼし）が 1 件でもあれば INTERNAL_ERROR で全体ロールバック**（C3。6.4 と同じ） |
| 添付なしだけ | 付与なしで受け取り済み（`delivery_*` なし） | 変更なし |

トランザクション: 対象の読み取り・付与・受け取り済みの更新を 1 つで行う。途中の失敗はすべてロールバック。冪等: 6.3 と同じ（別キーの再実行は、受け取り済みのメールが対象外になり、ID 指定なしでは対象が 0 件なら MAILBOX_NOT_FOUND）。

### 7.4 C4（Q10）の根拠

3 節のとおり、`[id, id]` で gold が 200（二重付与）になることを実行で再現した。変更後は、(1) UseCase で重複排除、(2) 受け取り済みの反映をループ内に移す、の二重で防ぐ。`ReceiveAllRequest` に `distinct` は付けない（クライアントの重複を 422 にしても利益が無く、許したうえで 1 件に畳む方が冪等キー再送との相性がよいため。仮置き（人の確認待ち））。

### 7.5 MB-U1: 受け取れないメールは一括の対象から外す

**人の決定（2026-12-04。出典: ユーザー決定）**: 受け取れない種別の添付（`custom`＝ハンドラが無い。未知の種別も）を含むメールが未受け取りで 1 通でも残ると、ID 指定なしの `receive_all` が C3（unique_id 照合で INTERNAL_ERROR・全体ロールバック）により全体失敗になり、誰の分も受け取れなくなる（クライアント設計の MB-U1。重大）。**一括受け取りの対象から外す**（受け取れないメールは一括の対象にしない。残りは受け取れる）。単体 `receive` は現行どおり受け取れない扱いのまま（`custom` を受け取れるようにするかは別の未決）。

**AI の仮置き（人の確認待ち）**:

| 項目 | 内容 |
| --- | --- |
| 「受け取れないメール」の判定 | メールの添付に、(1) `ContentType` に無い**未知の種別**（`toResources` が MASTER_DATA_NOT_FOUND を投げる種別。付与量に関わらず）、(2) 配送のハンドラが**登録されていない種別**（`custom` など。付与量 0 の添付は付与の対象外なので見ない）のどちらかが 1 つでもあれば、そのメールを受け取れないとする（メール単位。添付の一部だけは受け取らない） |
| 判定の置き場・取り方 | `MailboxDeliveryService::canReceive()`。ハンドラの有無は `ResourceDeliveryService::supportedTypes()`（登録されたハンドラの `supports()` から取る）から取り、**ハードコードしない**（ハンドラを足せば自動で受け取れるようになる） |
| `skipped_count` | ID 指定なしでも、外した件数を数える（応答の形は増やさない。キーは既存の `skipped_count` のまま） |
| ID 指定なし | 対象（未受け取り・期限内・カテゴリ内）から外す。外した後が 0 件なら MAILBOX_NOT_FOUND。残りは受け取る |
| ID 指定 | 指定のうち受け取れないメールも外して `skipped_count` に数える（受け取り済み・期限切れと同じ扱い。外した結果が 0 件でもエラーにせず `total_count = 0`） |
| 単体 `receive` | 変えない（`custom` を含むと INTERNAL_ERROR・受け取り済みにならない） |
| 残る課題 | 受け取れないメールは一覧に未受け取りのまま残る（クライアントがどう見せるかはクライアント設計）。`custom` を受け取れるようにするかは別の未決 |

## 8. `POST /api/mailbox/lock` — ロックの付け外し

### 8.1 Post

| 項目 | 型 | 必須 | 検証 | 説明 |
| --- | --- | --- | --- | --- |
| trx_mailbox_id | int | 必須 | `required`・`integer`・`min:1` | |
| is_locked | bool | 必須 | `required`・`boolean` | true でロック（期限切れの自動削除から守る）、false で解除 |

### 8.2 Response

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| trx_mailbox_id | int | 不可 | |
| is_locked | bool | 不可 | 渡された値をそのまま返す |

### 8.3 処理（現行。変更なし）

1 トランザクションの中で `selectByIdForUpdate`（`FOR UPDATE`）で読み直す。① 行が無い・他人 → MAILBOX_NOT_FOUND ② 削除済み → MAILBOX_ALREADY_DELETED ③ `is_protected` を更新。ロックしても受け取り・既読・一覧の表示は変わらない。同じ値の再実行は結果が変わらない（冪等）。期限切れ・受け取り済みでもロックできる（読んだ。要件の表どおり）。`updated_resources` は返さない。

**注意（C2 との関係）**: `lock` だけ削除済みを MAILBOX_ALREADY_DELETED で返し、C2 の `open`・`receive`・`receive_all` は MAILBOX_NOT_FOUND で返す。理由は、既存の `lock` のコードと要件（F13）が ALREADY_DELETED を定めているため。変えない（overview N2・要件の表）。クライアントは両方を「このメールは無い」として扱える。

## 9. 排他と冪等のまとめ

| API | 冪等キー | 行ロック（変更後） | 備考 |
| --- | --- | --- | --- |
| list | 付けない | なし | 読み取りのみ。ただし `player.lock` は通る（認証後の POST は全て `auth.token` → `idempotency` → `player.lock` の下）。同じプレイヤーの別リクエスト処理中は待ち、取れなければ 409 |
| open | 付ける | `FOR UPDATE`（N7 既定案。現行は無し） | 再実行で結果が変わらない |
| receive | 付ける（必須の扱い） | `FOR UPDATE`（同上） | 別キーの再実行は ALREADY_RECEIVED |
| receive_all | 付ける（必須の扱い） | ID 指定: ID ごとに `FOR UPDATE`（本人の行だけ。昇順。最大 100 件）。ID 指定なし: なし | 他人の行は読まず、ロックもしない（open・receive・lock も同じ） |
| lock | 付ける | `FOR UPDATE`（現行） | |

`player.lock` は同じプレイヤーの書き込みを直列にするが、**期限切れバッチは `player.lock` の外**で `is_delete` を書く。このため、バッチと競合する行ロックが要る（[sequence.md](sequence.md) の 5 節）。

## 10. 食い違い・新しく出た未解決点

| # | 内容 | 扱い |
| --- | --- | --- |
| D5 | 添付の種別は 12 種（要件・overview は 13 種と書いている）。db.md 5 節 | 実装が正。**Nexus 側（要件 `docs/requirements/mailbox.md` と全体設計 `docs/design/mailbox/overview.md` の「13 種」・`diamond`）の訂正が別途要る**（この文書は 12 種で書く。サーバーのリポジトリからは直せない） |
| D6 | `unread_counts` が 0 件のとき `[]`（JSON の配列）で、1 件以上でオブジェクトになる（実行で確認） | 現行のまま。クライアントが両方を受ける（S4 に伝える）。サーバーで常にオブジェクトにするかは仮置き（人の確認待ち）で**しない**（互換のため。S3 で `new \stdClass` 化するかを決めてもよい） |
| D7 | `updated_resources` は変化が無いと `[]`（配列）、変化があるとオブジェクト | 共通の仕様。クライアントが両方を受ける |
| D8 | `sort_desc` を返すがサーバーは並べない（db.md 5 節） | 現行のまま |
| D9 | `receive_all` の `delivery_summary.result_list` の `before_amount`・`after_amount` が 0（実行で確認） | 現行のまま。クライアントは使わない |
| D10 | `custom` 添付は受け取れない（単独は INTERNAL_ERROR、他と混ざると黙って落ちる。実行で確認） | 単体 `receive` は C3 で「混ざっても失敗にする」。**一括受け取りは、受け取れないメールを対象から外す**（人の決定 MB-U1。判定方法・`skipped_count` に数えることは仮置き。7.5 節）。`custom` を受け取れるようにするかは人の確認待ち（6.4） |
| U1 | MAILBOX_EXPIRED の番号 20005 とメッセージ | 仮置き（人の確認待ち） |
| U2 | `receive` の判定の順（受け取り済み → 期限切れ） | 仮置き（人の確認待ち） |
| U3 | C3 の検知方式（ポリシーのフラグ＋`unique_id` 照合。件数照合はしない。数量 0 の添付は付与の対象から除く。6.4） | 仮置き（人の確認待ち）。フラグの形は S3 で既存のポリシーに合わせて決める |
| U4 | 重複 ID を 422 にせず畳む（C4） | 仮置き（人の確認待ち） |
| U5 | 付与側の自然な例外条件が見つからず、Q4 は注入で再現した | 未確認の範囲として残す |
| U6 | HTTP 経由・冪等キー・`player.lock` を通した確認、実際の同時実行（バッチとの競合）の確認 | 未確認（S3 のテストで UseCase の同時実行と既存の `MailboxRowLockTest` の方式に合わせる） |
