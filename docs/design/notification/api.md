# 通知（notification）API 設計（S2）

機能 `notification` のサーバーの API 設計。実装済みの 3 API（`/notification/list`・`/read`・`/read_all`）を**実装を正として**表にし、今回の変更（C1・C2）を「現行」と「変更後」に分けて書く。新しい API は足さない。

- 要件: `Nexus/docs/requirements/notification.md`（**仕様の正本**）、全体設計: `Nexus/docs/design/notification/overview.md`、台帳: `Nexus/docs/progress/notification/progress.md`（C1〜C6・N1〜N8・Q1〜Q10 はそこの記号）
- DB: [db.md](db.md)、シーケンス: [sequence.md](sequence.md)
- 形式（HTTP 299 + `error_code`、`updated_resources`）は `.claude/api.md`・`docs/api/guides/api_resources.md`
- 凡例: 「読んだ」= コードを読んだだけ。「実行」= 一時的な Feature テストで確かめた（確認後に削除済み。リポジトリに残していない）。「未確認」= どちらもしていない。「決定（人）」= 人が回答した。人が既定案を採用したものもこれに含む（2026-12-06）。「仮置き」= AI が既定案で決めたまま、人の回答が無いもの（ページング・保持日数・削除〔台帳 N7〕と、新しいクラス名・定数名だけ）。サーバーは main `fea4ab9b`。

## 1. 結論

| 項目 | 内容 |
| --- | --- |
| API | 3 つ。すべて `POST`・認証必須（`auth.token` → `idempotency` → `player.lock`。`api/routes/api.php` L87 のグループ内、L160-162）。URL・メソッドは変えない |
| 変更（S3 で実装） | (1) `list` を**新しい順で最大 100 件**にする（C1）。(2) `payload` から内部のプレイヤー ID を落とす（C2）。(3) `payload` は空のとき `{}`（オブジェクト）で返す。項目（キー）の追加・削除は無い |
| `only_unread` と 100 件 | **未読だけを絞ってから、新しい順に 100 件**（4.3 節に理由。決定（人。既定案を採用。2026-12-06）） |
| 冪等キー | `list` は付けない。`read`・`read_all` は**付ける**（クライアントが操作ごとに新しい値。5 節。決定（人。既定案を採用）） |
| 新しいエラー | なし（通知に固有の業務エラーは無い） |
| 更新リソース | `read`・`read_all` は `updated_resources` を返さない（`docs/api/guides/api_resources.md` の表どおり。6 節） |
| 実行で確かめた現行の挙動 | 3 節（件数の上限なし・`payload` の `[]`・未知の種別で 500・冪等の再送・入力検証） |
| スキーマ | 変更なし（db.md） |

## 2. 共通

| 項目 | 内容 |
| --- | --- |
| ミドルウェア | `maintenance` → `platform`（`X-Platform` 必須）→ `master.version` → `auth.token` → `idempotency` → `player.lock`。メンテ中は 503。`X-Master-Hash` が古いと 200 に `X-Master-Update-Required: true`（共通） |
| 言語 | `title`・`body` は作成時の日本語を保存したまま返す（C4）。`Accept-Language` は効かない |
| 冪等キー | ヘッダー `X-Unique-Request-Identifier`。付け方は 5 節 |
| 排他 | `player.lock`。同じプレイヤーの別リクエストが処理中なら最大 5 秒待ち、取れなければ 409（40900）。ロック基盤の不達は 503（50300）。`list` も通る |
| 時刻 | 日時は `'Y-m-d H:i:s'` の文字列（UTC）。null のものは null |
| 本人確認 | `sys_player_id` は受け取らない（認証から決まる）。他人の通知・存在しない通知は区別しない（`read`。4.4 節） |

### エラー

通知に固有の業務エラー（`error_code`）は無い（`NotificationException` 等は無い。読んだ）。

| 状況 | HTTP | ボディ | 出どころ |
| --- | --- | --- | --- |
| 認証なし・トークン不正 | 401 | `{"error": ...}` | `auth.token`（実行: `NotificationEndpointTest` が 3 API とも確認） |
| `only_unread` が真偽値でない（`"abc"` など） | 422 | Laravel 標準 | `ListRequest`（実行） |
| `trx_notification_id` が無い・整数でない・1 未満 | 422 | Laravel 標準 | `ReadRequest`（実行: 0 と `"x"` で 422） |
| 排他が取れない・冪等キーが処理中 | 409 | `{"error_code": 40900, ...}` | `player.lock`・`idempotency` |
| メンテナンス中 | 503 | 共通 | `maintenance` |
| 保存済みの種別が `NotificationType` に無い | 500 | `{"error_code": 999, ...}` | `list` だけ（3 節。変更しない） |

## 3. 実行で確かめた現行の挙動

一時的な Feature テスト（`NotificationEndpointTest` の補助を流用。HTTP 経由なのでミドルウェアも通る。テスト用 DB。確認後に削除済み）の結果。

| 確認 | 条件 | 結果 |
| --- | --- | --- |
| 件数の上限 | 自分宛 150 件（未読 120・既読 30）を入れて `list` | **150 件すべて返る**。`unread_count = 120`。`only_unread = true` は 120 件（上限なし。C1 で変える） |
| 空の payload | `payload` が NULL の通知 | 応答の `payload` が **`[]`**（PHP の空配列が JSON の配列になる）。中身があるときは `{"sys_friend_apply_id": ...}` のオブジェクト。**形が一定でない**（C1 とあわせて S3 で `{}` に揃える） |
| 冪等キーの再送 | `read_all` を同じ `X-Unique-Request-Identifier` で 2 回 | 1 回目 `MISS`、2 回目 `HIT`（保存済みの応答。`X-Idempotency-Cache` ヘッダー）。間に新しい通知を入れても 2 回目は保存済みの `unread_count` を返す |
| キー無しの再実行 | `read_all` をキー無しで実行 | 通常どおり処理される（ヘッダー無しは素通し） |
| 未知の種別 | DB に `type = unknown_type_x` の行を直接入れて `list` | **500**（`"unknown_type_x" is not a valid backing value for enum ...`）。`NotificationAdapter::toDto` が `NotificationType::from()` で落ちる。**一覧全体が失敗する**。現行では `NotificationType` の値しか書かれないので起きないが、enum から値を消すと、その種別の保存済みの行がある利用者の `list` が壊れる（9 節。変更しない） |
| 他人・存在しない ID の `read` | 既存のテスト（`NotificationEndpointTest`） | 何も起きず 200、`unread_count` は現在値（読んだ） |
| 現行の通知の発行 | 既存のテスト（`NotificationDeliveryTest` L43・L112） | payload に `sender_sys_player_id`・`applicant_sys_player_id` が載ることをテストが固定している（**S3 で直す**。8 節） |

## 4. `POST /api/notification/list` — 一覧と未読数

### 4.1 Post

| 項目 | 型 | 必須 | 検証 | 説明 |
| --- | --- | --- | --- | --- |
| only_unread | bool | 任意 | `sometimes`・`boolean`（true/false/1/0/"1"/"0"） | true のとき未読だけ。省略は false |

絞り込み・ページングのほかの項目は無い（ページングは入れない。仮置き。台帳 N7。人の回答なし）。

### 4.2 処理

**現行**: 自分宛の通知を `id` の降順で**全件**読み、`unread_count`（自分の未読の全体数）を別に数える。トランザクションなし（読み取りのみ）。書き込み・`updated_resources` なし。

**変更後（C1。S3 で実装）**: 同じ処理に、**`LIMIT 100`** を付ける。100 は定数（`App\Domain\Notification\Constants\NotificationConst::LIST_LIMIT`。仮置きの名前）。`unread_count` は上限・`only_unread` に関わらず、**自分の未読の全体数のまま**（100 件の外の未読も数える）。並び（`id` の降順＝新しい順。受け手のシャード内の AUTO_INCREMENT で、作成順と一致する）は変えない。

### 4.3 `only_unread` と 100 件の組み合わせ（決定（人。既定案を採用。2026-12-06）: 未読を絞ってから 100 件）

| 案 | 内容 | 判断 |
| --- | --- | --- |
| A（採る） | `WHERE is_read = 0 ORDER BY id DESC LIMIT 100`。**未読だけの、新しい順 100 件** | 「未読だけに絞る」の意味（要件の体験 3）どおりで、100 件の外の未読も見える。SQL の自然な形（絞り込み → 並べ替え → 上限）で、実装が 1 本のクエリで済む |
| B | 新しい順 100 件を取ってから、その中の未読だけを返す | 採らない。最新 100 件がすべて既読だと、古い未読が残っていても `notification_list` が空になり、`unread_count > 0` と食い違う。「未読だけ」を求めて 100 件の外の未読が見えない |

- `only_unread = false`: 既読・未読を混ぜた新しい順 100 件。
- 注意: 未読が 100 件を超えていると、`only_unread` でも一部の未読は一覧に出ない（`unread_count` の方が大きい）。`read_all` は**見えていない未読も既読にする**（全件対象）。画面で「古い通知は出ない」とどう伝えるかは S4。
- 現行のクライアント設計は `only_unread` を使わない既定（overview N4）。サーバーは両方を受ける。

### 4.4 Response

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| notification_list | array of object | 不可（0 件は `[]`） | 通知。`id` の降順（新しい順）。**最大 100 件**（C1） |
| unread_count | int | 不可 | 自分の未読の全体数（上限・絞り込みの影響を受けない） |

`notification_list` の要素:

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| trx_notification_id | int | 不可 | `trx_notification.id`。`read` に渡す |
| type | string | 不可 | 種別。`NotificationType` の 16 種のどれか（`friend_apply_received` / `friend_apply_accepted` / `guild_apply_received` / `guild_apply_accepted` / `guild_apply_rejected` / `mission_completed` ほか。現行で保存されるのは個人宛の 5 種）。クライアントは未知の値を既定のアイコンで出す |
| title | string | 不可 | 作成時の日本語（保存済み） |
| body | string | 不可 | 同上 |
| payload | object | 不可 | 種別ごとの追加データ。**変更後は常にオブジェクト（空は `{}`）**。キーは db.md 6.1 の許可リストだけ（内部のプレイヤー ID は載らない）。クライアントは使わない（C3） |
| is_read | bool | 不可 | 既読か |
| read_at | string | **可** | 既読日時（`Y-m-d H:i:s`、UTC）。未読は null |
| created_at | string | 不可 | 作成日時（`Y-m-d H:i:s`、UTC） |

`payload` のキー（変更後）:

| 種別 | キー（値は整数） |
| --- | --- |
| `friend_apply_received`・`friend_apply_accepted` | `sys_friend_apply_id` |
| `guild_apply_received`・`guild_apply_accepted`・`guild_apply_rejected` | `sys_guild_apply_id`、`sys_guild_id` |
| 上記以外 | なし（`{}`） |

空の一覧の形は `{"notification_list": [], "unread_count": 0}`（読んだ）。

## 5. 冪等・排他（`list`・`read`・`read_all` で共通の考え方）

| API | 冪等キー | 理由 |
| --- | --- | --- |
| `list` | **付けない** | 参照だけ。キーを付けると、保存済みの応答が 24 時間返り、**古い一覧・古い `unread_count` が返る**（実行: `HIT` で保存済みを返す）。さらに、冪等の保存は `json_decode(..., true)` を通すため、空の `payload` `{}` が `[]` に戻って返る（形が一定でなくなる）。業務エラー（299）も保存されるため、`.claude/api.md` の方針どおり付けない。付けるなら毎回新しい値（意味が無い） |
| `read` | **付ける**（決定（人。既定案を採用）） | 書き込み系は毎回付ける規約（`mailbox/open` など）に揃える。`player.lock` が同時の二重実行を直列にし、`read` 自体も何度呼んでも結果が同じ（`is_read = 0` の行だけ更新）なので、**付けなくても壊れない**。付ける利点は、通信断のあとの再送や二重タップを保存済みの応答 / 409 で受けられる点。**業務エラー（299）が無い API なので、「保存された 299 が返り続ける」罠が無く、キーの再利用に害が無い**（クライアントの `IdempotencyKey` の規則: 業務エラー以外の失敗は同じキーで再送してよい） |
| `read_all` | **付ける**（決定（人。既定案を採用）） | 同上。注意: 同じキーの再送には、1 回目の `unread_count` が返る（再送の間に届いた通知は数に入らない）。次の `list` で最新になる。画面は応答の数でバッジを描き直す前提で足りる |

- キーの寿命は「ひとつの操作」（行を 1 回押す・「すべて既読」を 1 回押す）。次の操作では作り直す（キャッシュのキーは `idempotency:{player_id}:{キー}:{path}` で、`read` と `read_all` は別のパス）。
- キーは**必須ではない**（付けなくてもエラーにならない。実行）。サーバー側の変更は無い。クライアントの付け方は S4（台帳 N5）。
- 排他: 3 つとも `player.lock`（読み取りでも通る。行ロックは使わない）。

## 6. `POST /api/notification/read` — 1 件を既読にする

### 6.1 Post

| 項目 | 型 | 必須 | 検証 | 説明 |
| --- | --- | --- | --- | --- |
| trx_notification_id | int | 必須 | `required`・`integer`・`min:1` | 既読にする通知。無い・整数でない・0 以下は 422 |

### 6.2 処理（変更なし）

`executeWithTransaction` の中で、通知を主キーで引き（本人のシャード）、**存在し、かつ自分宛なら**未読の行だけ既読にして `read_at` を記録する。他人の通知・存在しない ID は**何もせず成功**（エラーにしない。ID の総当たりで他人の通知の有無を探られないため。要件・Q8 の既定案どおり）。すでに既読のものは変わらない（冪等）。最後に既読後の未読数を数えて返す。

### 6.3 Response

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| unread_count | int | 不可 | 既読にした後の自分の未読の全体数。他人・存在しない ID のときは現在の数 |

- 更新リソース: `updated_resources` なし（`trx_notification` は `ReturnedAsUpdatedResource` の 7 テーブルに含まれない。`docs/api/guides/api_resources.md` の `notification/read`・`read_all`＝「なし」。読んだ）。`#[DoesNotReturnUpdatedResources]` は不要（`UseCaseTrait` L98-105 の例外は `QueryManager` 経由の更新があるときだけで、`trx_notification` は `DB::table` の直接更新のため。将来 `QueryManager` 経由に変えたときは、付けるか返すかを決め直す）。
- エラー: 2 節（業務エラーなし）。

## 7. `POST /api/notification/read_all` — すべて既読にする

### 7.1 Post

なし（`ReadAllRequest` の `rules()` は空）。ボディの余分なキーは無視される（読んだ）。

### 7.2 処理（変更なし）

`executeWithTransaction` の中で、自分の未読をすべて既読にし（`is_read = 0` の行だけ。`read_at` を記録）、既読後の未読数を数えて返す。**一覧に出ていない古い未読も対象**（100 件の上限は `list` の返却だけ）。未読が無くても成功する。

### 7.3 Response

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| unread_count | int | 不可 | 通常 0（処理中に届いた通知があれば、その数。`player.lock` は同じプレイヤーのリクエストだけを直列にし、通知の作成ジョブは止めない） |

更新リソース・エラーは `read` と同じ。

## 8. 変更（S3 で実装）

この段階では実装しない。S3 で次を直す。

| # | 変更 | 場所（読んだ） | 内容 |
| --- | --- | --- | --- |
| 1 | `list` を 100 件に（C1） | `packages/nexus-notification` の `NotificationRepositoryInterface::selectByPlayerId`・`NotificationService::findByPlayer`、`App\Repositories\Shard\NotificationRepositoryAdapter::selectByPlayerId`、`ListUseCase` | 引数に `?int $limit = null` を足す（省略は従来どおり全件）。**`limit` が null のときは従来どおり 2 引数で呼ぶ**（`findByPlayer` は `$limit === null` なら `selectByPlayerId($playerId, $onlyUnread)`、そうでなければ 3 引数）。これで `NotificationServiceTest` L205・L216 の Mockery の `->with(1, false)`・`->with(1, true)` は落ちない。100 件を渡す側の新しいテストは、`->with(1, false, 100)` で足す（S3）。Adapter は `orderByDesc('id')` のあとに `->limit($limit)`。`ListUseCase` が定数 `NotificationConst::LIST_LIMIT = 100` を渡す。`unread_count` は従来どおり `countUnread` |
| 2 | payload の許可リスト（C2） | 新規 `App\Domain\Notification\Support\NotificationPayload`（仮置きの名前。種別ごとのキーの許可リスト。db.md 6.1） | `filter(NotificationType, array): array` が、許可リストのキーだけを残す。許可リストに無い種別は空 |
| 3 | 書き込み側で通す | `SendNotificationJob::handle`・`SendGuildNotificationJob::handle` | `notify` / `notifyGuild` に渡す前に `NotificationPayload::filter` を通す（旧コードがキューに積んだジョブも落とす。保存とブロードキャストの両方が同じ内容になる） |
| 4 | 発行元から落とす | `NotifyOnFriendApplySent`・`NotifyOnFriendApplyAccepted`・`NotifyOnGuildApplySent`・`NotifyOnGuildApplyAccepted`・`NotifyOnGuildMemberLeft` | 内部のプレイヤー ID のキー（`sender_sys_player_id`・`receiver_sys_player_id`・`applicant_sys_player_id`・`sys_player_id`）を payload から外す（フィルターが安全網。発行側の機能の中身は変えない） |
| 5 | 読み出し時に落とす | `ListResponse` | 保存済みの payload にも `NotificationPayload::filter` を通す。空は `new \stdClass`（`{}`）で返す。`ResponseKeyNamingTest` の `OBJECT_KEYS` に `payload` の扱いが要るかを確認する（連想配列のキーの検査） |
| 6 | テスト | `NotificationEndpointTest`・`NotificationDeliveryTest`（L43・L112 の内部 ID の assert を直す）・新規 | (a) 150 件で `list` が 100 件・新しい順・`unread_count` が全体。(b) `only_unread` で未読 120 件のとき 100 件・最新の未読から。最新 100 件が既読で古い未読があるとき、未読が出る。(c) 保存済みの payload に内部 ID があっても返らない。(d) 空の payload が `{}`。(e) 通知の発行で内部 ID が保存されない。(f) `read_all` が一覧に出ない未読も既読にする。(g) 同じキーの `read_all` / `read` の再送が `HIT` |
| 7 | 録画用シーダー | `RecordingNotificationSeeder` ほか（db.md 8 節） | 作る |
| 8 | 要件・台帳 | Nexus の `requirements/notification.md` の Q2・「一覧は全件」・payload の表 | 100 件・payload の変更に合わせて直す（Nexus 側の `design-change`。overview 6 節。この PR では直さない） |

- マイグレーション・Model・ルートの変更は無い。
- 影響範囲: クライアントに `notification/list` を呼ぶコードはまだ無いので、応答の変更（100 件・`payload` の形）で壊れるクライアントは無い（クライアントの `.gd` を検索。読んだ）。ブロードキャスト（`notification.created`）の `payload` も同じ許可リストになる。

## 9. 変更しないこと（確かめたことと理由）

| 事項 | 内容 |
| --- | --- |
| 他人・存在しない ID の `read` | 成功を返す（Q8 の仮置きどおり）。エラーにしない |
| 未知の種別で `list` が 500 | 現行の発行は `NotificationType` の値だけ。**`NotificationType` の値は削除しない**（運用ルール）。直すなら `NotificationAdapter::toDto` が未知の種別の行を読み飛ばす形。今回は変更しない（11 節 #3。決定（人）） |
| 通知を押したときの遷移 | サーバーは関与しない（C3。`read` の仕様のまま） |
| 言語 | 日本語の文面を保存（C4） |
| ギルド全員宛 | 保存しない。ブロードキャストだけ（対象外）。payload の内部 ID の扱いだけ db.md 6.1 のとおり直す |
| トースト・Reverb の接続・チャンネル認証 | 実装済みで変更しない。ping の間隔と 35 秒の整合（Q10）、前面復帰時の再接続（Q5）、トーストの見た目（Q3）は**実機・実行で確かめる**（この設計では確かめていない。S5） |
| 削除・保持期間・ページング | 入れない（台帳 N7。人の回答が無い。**仮置き**） |

## 10. 未読数の取得経路（台帳 N2）

ホームのバッジの数をどこから取るか。**現行は `list`・`read`・`read_all` の応答にしか未読数が無い**。login の応答（`HomeResponse`）に、通知・メールの未読数は無い（`api/app/Domain/Login` に `unread` が無い。読んだ）。

| 案 | 内容 | サーバーの影響 |
| --- | --- | --- |
| (a)（**決定（人。既定案を採用。2026-12-06）**） | サーバーは変えない。バッジの数字は出さず、一覧を開いたときに更新する（home-player-info は「枠だけ・数字なし」） | なし |
| (b) | login の応答に `notification_unread_count` を足す | `LoginUseCase`・`HomeResponse` に 1 項目（本人のシャードへ `COUNT` 1 本。login はすでに本人のシャードを読む）。`HomeSnapshotTest` と契約の文書（`docs/api/guides/api_resources.md` ではなく login の設計 `docs/design/home-player-info/api.md`）の直しが要る。login の `design-change` |
| (c) | 軽い API（`POST /notification/unread_count`）を足す | 新しい API 1 つ（ルート・Request・UseCase・Response・テスト）。冪等キーは付けない |

人が決めていない。(a) で進め、数字を出すと決まったら S4 でクライアントの出し方と一緒に (b) か (c) を選ぶ（「数字は出さない」を変えるのは home-player-info の `design-change`）。

## 11. 確認事項と決定（人の回答 2026-12-06: 全て既定案で OK）

| # | 内容 | 決定（人。既定案を採用。2026-12-06） |
| --- | --- | --- |
| 1 | ギルド全員宛（`guild_member_joined` / `guild_member_left`）の payload からも `sys_player_id` を落とすか（発行は対象外だが、内部 ID の露出は C2 の対象） | 落とす |
| 2 | `read`・`read_all` に冪等キーを付けるか | 付ける（書き込み系の規約に揃える） |
| 3 | 未知の種別の行で `list` が 500 になる件を直すか | 直さない（enum の値を消さない運用） |
| 4 | 応答に「まだある」を示す項目（`has_more` など）を足すか。100 件を超える通知の見せ方は S4 | 足さない（`notification_list` が 100 件で判断できる） |
| 5 | N2 のバッジの数の出し方（10 節） | (a) サーバーは変えず、数字を出さない |
| 6 | C2 の「公開 ID に揃えるか載せない」のうち、「載せない」を選ぶか | 載せない |
| 7 | `sys_friend_apply_id`・`sys_guild_apply_id`・`sys_guild_id` を payload に残すか（残す理由は「他の API がすでに返している ID」だけ） | 残す |

人が決めていなくて仮置きのままのもの: ページング・保持日数・削除（台帳 N7。人の回答なし）、新しいクラス名・定数名（`NotificationConst::LIST_LIMIT`・`NotificationPayload`・`RecordingNotificationSeeder` など）。
