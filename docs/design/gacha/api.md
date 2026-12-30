# ガチャ API 設計（S2）

機能 `gacha` のサーバー API 設計。**新しいエンドポイントは作らない**（`gacha/list` は作らない。人の決定）。既存の `POST /api/gacha/draw` を確定し（Post は変えず、日跨ぎの判定のため業務エラー 1700 を足す）、`POST /api/auth/login` の応答に `trx_gacha_list` と `daily_reset_at` を足す。

- 全体設計: `Nexus/docs/design/gacha/overview.md`（Nexus リポジトリ。マージ済み）。要件: `Nexus/docs/requirements/gacha.md`（要件の ID は G-F1 などで指す。決定は複製しない）
- DB: [db.md](db.md)（同時に書いている。この文書は db.md の内容に依存しない範囲で書く）
- login・認証・共通ヘッダー・冪等・排他・エラーの形の共通事項: [title-to-home の api.md](../title-to-home/api.md)（1 節・6 節。**ここには複製しない**）。login の項目の確定の書き方: [home-player-info の api.md](../home-player-info/api.md)
- 確かめ方の凡例: 「読んだ」= コードを読んだだけ（実行していない）。「未確認」= 読んでも実行しても確かめていない。**この文書の作成では、コードの実行（テスト・API 呼び出し・artisan）は一切行っていない。** 「実行」と書いた項目は無い。

## 1. 結論

| 項目 | 結論 |
| --- | --- |
| 新しい API | なし |
| `POST /api/gacha/draw` | 現行の契約を確定する（2 節）。**Post は変えない。日跨ぎの判定のために、業務エラー `DAY_CHANGED`（1700）を足す**（サーバーが `sys_player.last_login_at` と今日の区切りを比べる。C9。2.4・4 節）。応答には `trx_gacha`（`daily_reset_at` を含む）を `updated_resources` の外側で足す（2.3 節）。**`updated_resources` に `trx_gacha` は入らない**（2.5 節） |
| `POST /api/auth/login` | 応答に **`trx_gacha_list`**（配列。開催中のガチャごとに 1 要素。3.2・7 節で確定）と **`daily_reset_at`**（文字列。**プレイヤーの `trx_gacha` の行の `daily_reset_at` の最大値を返す**（規則は 3.1 節）（login が区切りを過ぎた行を今日の区切りに更新する。draw で作られた行は now を持ちうるので、返す値が今日の区切りとは限らない。3.3 節）。**プレイヤーの `trx_gacha` の行が 1 つも無いときだけ**、`calcGameDayStart()` を返す（この場合だけ計算値））を足す。login は、その日の最初の login のとき、区切りを過ぎた `trx_gacha` の行を更新する（3.3 節。C10）。既存の項目は変えない |
| U1 | 3.2 節で確定（項目の形） |
| U2（次の区切り） | **決定。** クライアントは `DAY_START_TIME` を持たず、区切りの時刻を計算しない。日跨ぎの判定はサーバーが行い（`sys_player.last_login_at` が今日の区切りより前なら 1700）、draw の Post に区切りの値は入れない。クライアントはそのエラーで、その画面から login を呼び直す（4 節） |
| U7 | draw のルートは `auth.token`・`idempotency`・`player.lock` の中にある（5 節。読んだ）。残りは未確認 |
| U9 | サーバーの判定は `ClockUtility::now()`。クライアントは配られたマスターと応答で判断し、端末時刻は使わない方針（6 節） |
| U10 | **サーバーが既定値で返す**（7 節） |
| U11 | この文書の範囲外。db.md は「読んだ範囲では対象（未確認）」。確定枠の表名は現行名（`mst_gacha_step_bonus`・`mst_gacha_step_bonus_content`）で書く（9 節 A9） |

## 2. POST /api/gacha/draw

### 2.1 ミドルウェア・認証・冪等・ロック

- ルート定義（`api/routes/api.php`。読んだ）: 外側から `maintenance` → `platform` → `master.version` の group の中の、`['auth.token', 'idempotency', 'player.lock']` の group に入っている。ほかの認証付き POST（mailbox・trade など）と同じ並び。全 API 共通の `ResolveLanguage` → `CheckMasterHash` は title-to-home の api.md 1 節のとおり。
- 認証: `Authorization: Bearer {access_token}`。プレイヤー ID はトークンから取る（`ApiSession::getSysPlayerId()`。読んだ）。トークン不正は 401（`error_code` 無し）。
- 冪等: ヘッダー `X-Unique-Request-Identifier`。仕組みは title-to-home の api.md 1 節の「冪等」のとおり（キーは `idempotency:{player_id}:{キー}:{path}`。**保存は 24 時間**。同じキーの完了済みの再送には保存済みの応答を返し `X-Idempotency-Cache: HIT`。処理中は 409(40900)。業務エラー（299）も保存される（title-to-home の冪等の表の記述を根拠。読んだ。実測はしていない。未確認）。失敗後の再試行は新しい冪等キーで行い、通信失敗（応答が届かなかった）の再送だけ同じキーを使う。ヘッダーが無いと**冪等チェックは素通し**）。
  - **クライアントは draw のたびに必ず新しいキーを振る**（G-F8）。通信失敗（応答が届かなかった）の再試行（U6）だけ同じキーで再送する。業務エラー（299）を受けた後の再試行は新しいキーにする（299 も保存されるため。上記）。
  - ガチャの履歴 `log_action_gacha_draw` には、この `X-Unique-Request-Identifier` を `unique_request_id` として書く（ヘッダーが無ければ UUID を振る。`DrawUseCase`。読んだ）。**これは履歴を追うためのもので、二重実行の防止は上の冪等ミドルウェアが担う**（履歴の一意制約が再送を弾く、とは読めていない。未確認）。
- プレイヤーロック: `player.lock`（`Cache::lock("player_request:{player_id}", 30 秒)` を 5 秒まで待つ。取れなければ 409(40900)、基盤不達は 503(50300)）。冪等はロックより外側なので、HIT の再送はロックを待たない。詳細は title-to-home の api.md 1 節。

### 2.2 Post

`DrawRequest`（読んだ）。JSON ボディ。

| 項目 | 型 | 必須 | 検証 | 説明 |
| --- | --- | --- | --- | --- |
| mst_gacha_id | string | 必須 | `required`・`string`・最大 255 文字 | `mst_gacha.id`。存在・有効・期間は UseCase が検証する（2.4 節） |
| draw_count | int | 必須 | `required`・`integer`・`in:1,10` | 1 回か 10 回 |
| selected_candidate_id | string または null | 任意 | `nullable`・`string`・最大 255 文字 | 確定枠の候補（G-F6）。`mst_gacha_step_bonus_content.id`（`DrawRequest` の記述。読んだ）。**必要な場面を満たしているかの検証は UseCase 側**（19007・19008）。キーを付けない・null のどちらも同じ扱い |

入力不正は Laravel 標準の検証エラー（`{"message", "errors": {...}}`）。日跨ぎの判定に Post の値は使わない（`sys_player.last_login_at` を読む。4 節）。

### 2.3 Response

`DrawResponse::toArray()`（読んだ）。すべてのキーが常に出る。キーは snake_case。

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| prize_list | array | 不可 | 景品の配列（抽選の順。要素は下表。`draw_count` と同じ件数） |
| current_step | int | 不可 | 引いた後の現在のステップ番号（ステップ式でないガチャでは、引く前の値のまま。初回は 1） |
| daily_draw_count | int | 不可 | 本日（区切りで数える）の引いた**回数**。10 連は 10 回として数える（Q2 の決定。景品の個数ではなく、引いた回数）。**応答の値は、引いた後の DB の値と一致させる契約**（現行は日次が +1 で数えられ、応答は二重に足されて DB と合わない。読んだ。S3 で直す。8 節 C7） |
| total_draw_count | int | 不可 | 累計の引いた回数。10 回引くと +10。**応答の値は、引いた後の DB の値と一致させる契約**（現行は二重に加算されて DB より 10 多く返る。読んだ。S3 で直す。8 節 C7） |
| has_next_step | bool | 不可 | 次のステップがあるか（`next_step_info` が null でないときだけ true） |
| next_step_info | object | **null 可** | ステップ式で次のステップがあるときだけ入る。`{ "step_number": int, "draw_count": int }`（下の注） |
| trx_gacha | object | 不可 | 引いたガチャ 1 件の進行（**1 件なので、キーも `trx_gacha`（配列でない）。`updated_resources` の外側**。人の決定）。要素は 3.2 節の要素（`mst_gacha_id`・`current_step`・`daily_draw_count`・`total_draw_count`・`is_delete`）に **`daily_reset_at`**（文字列。引いた後の値）を足した形。`daily_reset_at` は参考の値で、次の draw の Post には入れない（4 節） |
| updated_resources | object | 不可 | 2.5 節（`trx_gacha` は入らない） |

`prize_list` の要素（`GachaPrize::toArray()`。読んだ）:

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| content_type | string | 不可 | 景品の種類（`item` `unit` `equipment` など） |
| content_mst_id | string | 不可 | 景品のマスター ID |
| content_option | object | **null 可** | 景品オプション |
| amount | int | 不可 | 獲得数（1 以上） |
| rarity | int | 不可 | レアリティ（0 以上） |
| is_guaranteed | bool | 不可 | 確定枠で獲得したか |

- `next_step_info.draw_count` の型は、コード上は `mixed`（`DrawResponse` の注釈。マスターの値をそのまま入れる）。マスターの列は整数と読めるが、JSON でどの型で出るかは**未確認**。クライアントは整数として扱い、確認は S3 のテストで行う。
- `hasNextStep` は「次のステップの行がある」ではなく、「次のステップ番号を計算でき、その行がある」である。**ループするステップに戻る場合も次の番号があるので true になりうる**（`DrawUseCase::calculateNextStep`。読んだ）。ループも次も無いガチャは、現在のステップを維持し `next_step_info` は、現在のステップの行があればそのステップの情報が入る（読みの範囲。実挙動は未確認。S3 のテストで確かめる）。
- 日時は `trx_gacha.daily_reset_at` だけ返す（4 節）。ほかの日時（`daily_reset_at`・`total_reset_at` など）は返さない。

例（ステップ式でない 1 回）:

```json
{
  "prize_list": [
    { "content_type": "item", "content_mst_id": "potion", "content_option": null, "amount": 1, "rarity": 1, "is_guaranteed": false }
  ],
  "current_step": 1,
  "daily_draw_count": 1,
  "total_draw_count": 1,
  "has_next_step": false,
  "next_step_info": null,
  "trx_gacha": { "mst_gacha_id": "gacha_001", "current_step": 1, "daily_draw_count": 1, "total_draw_count": 1, "is_delete": false, "daily_reset_at": "2026-12-24T00:00:00+00:00" },
  "updated_resources": { "trx_item_list": [ { "mst_item_id": "potion", "free_amount": 4, "paid_amount": 0, "is_delete": false } ] }
}
```

### 2.4 エラー

業務エラーは HTTP **299**、`{"error_code": int, "message": string}`（`_BaseController::execute()`。title-to-home の api.md 1 節「エラーの形」のとおり。本番では `message` が固定文言になる）。コード 19001〜19010 は `GameErrorCode`（読んだ）。**1700 は新設（S3。仮置き）**。「どこで出るか」は `GachaValidationService`・`GachaCostService`・`DrawUseCase`（読んだ）の範囲。

| error_code | 定数 | 意味・出る条件 |
| --- | --- | --- |
| 19001 | GACHA_NOT_FOUND | `mst_gacha_id` のマスターが無い |
| 19002 | GACHA_INACTIVE | マスターはあるが `is_active` が偽 |
| 19003 | GACHA_NOT_AVAILABLE | 開催期間の外（開始前・終了後）。イベントに入っているガチャはイベントのプレイ期間で判定する |
| 19004 | GACHA_DAILY_LIMIT_EXCEEDED | 日次の上限（`daily_limit` が 0 より大きい）を超える。回数は「引いた回数」で数える（10 連は 10 回）。判定は `daily_draw_count + drawCount > daily_limit`（残り 1 回で 10 連は拒否。残り 10 回なら 10 連は通る） |
| 19005 | GACHA_COST_NOT_FOUND | 指定した `draw_count` のコストのマスターが無い。コストの種類が不明（`diamond` `paid_diamond` `item` 以外）・`item` なのに `cost_mst_id` が無いときも同じコード |
| 19006 | GACHA_STEP_NOT_FOUND | ステップのマスターが見つからない。**現行では出ない**（定義のみ。`api/app`・`packages` で投げる箇所が見つからない。読んだ）。出すかは S3 で決める |
| 19007 | GACHA_CANDIDATE_NOT_FOUND | 選んだ候補が存在しない。**現行では出ない**（パッケージは `GachaDrawException`（`CODE_INVALID_CANDIDATE`）を投げるが、`GameException` への変換が無い。読んだ）。**S3 で出すようにする**（8 節 C6） |
| 19008 | GACHA_CANDIDATE_REQUIRED | 候補の選択が必要なのに `selected_candidate_id` が無い。**現行では出ない**（`GachaDrawException`（`CODE_MISSING_CANDIDATE_ID`）のまま。変換が無い。読んだ）。**S3 で出すようにする**（8 節 C6） |
| 19009 | GACHA_INVALID_DRAW_COUNT | 回数が不正。**現行では出ない**（投げる箇所が見つからない。`draw_count` は FormRequest で 1・10 に絞られるので、通常は入力検証のエラーが先。読んだ） |
| 19010 | GACHA_NO_PRIZES_AVAILABLE | 抽選できる景品が無い（マスターの不整合）。**現行では出ない**（`GachaDrawException`（`CODE_NO_PRIZES` など）のまま。読んだ。S3 で変換を決める） |
| 1700 | DAY_CHANGED | **新設（番号は nexus-login の 1700〜1799 から採番。定義は `NexusLogin\Exceptions\LoginErrorCode::DAY_CHANGED`。`GameErrorCode` はそれを参照する）。** `sys_player.last_login_at` が今日の区切り（`calcGameDayStart()`）より前（日付の区切りをまたいだ）。BEGIN の前に判定し、書き込みはしない。クライアントはこのエラーを受けたら、その画面でログインのシーケンスを呼び直す（4 節）。8 節 C9 |

- 1700 は新設（S3 で実装。現行では出ない）。「現行で出る」のは 19001〜19005 の 5 つ（`GachaValidationService`・`GachaCostService`。読んだ）。19006〜19010 は定義だけで、投げる箇所が見つからない（読んだ。実行はしていない）。
- **`GachaDrawException` を `GameException` に変換する箇所が無い**ので、現行では抽選の失敗（候補の未指定など）が 299 の業務エラーにならず、別の経路（未処理の例外）で返ると読める（**実挙動は未確認**）。S3 で `GachaDrawException` を `GameException`（19007・19008 ほか）に変換する（8 節 C6）。変換するまで、クライアントは 19007・19008 を前提にしない。

ガチャのコード以外に出うるもの（既存のコード。クライアントは `error_code` で分ける）:
- 足りない: ダイヤは `DIAMOND_NOT_ENOUGH`（**1902**）、アイテムは `ITEM_NOT_ENOUGH`（**1901**）（`BusinessLogicException`。`GachaCostService`。読んだ）。数値は、`GameErrorCode::DIAMOND_NOT_ENOUGH` が `ResourceErrorCode::INSUFFICIENT_DIAMOND`（1902）を、`ITEM_NOT_ENOUGH` が `ResourceErrorCode::INSUFFICIENT_ITEM`（1901）を参照していることで確かめた（`packages/nexus-core/src/Resource/Exceptions/ResourceErrorCode.php`）。どちらも業務エラー（HTTP 299）で返る。G-F9 のクライアントの文言は、これらも含めて S4 で決める。
- 409(40900)（二重処理中）・503(50300)・401・503（メンテ）・入力検証のエラー: title-to-home の api.md 1 節のとおり。

### 2.5 更新リソース（updated_resources）

- 書く: コストの消費で `trx_diamond`（ダイヤ消費）または `trx_item`（アイテム消費）。景品の付与は、現行の景品の種類 `item`・`unit`・`equipment` に限る（`mst_gacha_prize` / `mst_gacha_step_bonus_content` の `content_type` と `GachaPrizeService` の配送先を読んだ）。付与で `trx_item`・`trx_unit`・`trx_equipment` が更新されうる。**景品から `trx_wallet`・`trx_stamina` が更新されることは、現行の経路では無い**（読んだ）。進行の更新で `trx_gacha`（ただし `updated_resources` には載らない。下記）、履歴で `log_action_gacha_draw`。
- `updated_resources` に載るのは、`ReturnedAsUpdatedResource` を実装したモデルだけ（許可リスト方式。`UpdatedResources`。読んだ）。現行で実装しているのは `SysPlayer`・`TrxStamina`・`TrxUnit`・`TrxDiamond`・`TrxItem`・`TrxEquipment`・`TrxWallet`（`api/app` の検索。読んだ）。**`TrxGacha` と履歴は実装しておらず、`updated_resources` には載らない。**
- このため、`trx_gacha` は `updated_resources` に載せず、**応答の `trx_gacha`（`updated_resources` の外側。2.3 節）**と、`current_step`・`next_step_info` で更新する（overview の U4 の既定案と合う）。`TrxGacha` を許可リストに足すか（`trx_gacha_list` を `updated_resources` に出すか）は、**足さない**を既定案にする。理由: 応答に同じ情報が既にあり、足すと 1 つの値が 2 か所に出て食い違いうる。足す場合は設計を直す（S3 の前に決める。9 節 A1）。
- 失敗（299・409 など）のときはコミットされないので、`updated_resources` は付かない（読んだ範囲。`executeWithTransaction` がコミット後に付ける）。クライアントは失敗時に所持を取り直す（overview 4.3 の 5）。
- 冪等 HIT の再送は、保存済みの応答（`updated_resources` を含む）をそのまま返す。

### 2.6 トランザクション・順序（読んだ）

1. 検証（トランザクションの外）: マスターの存在・有効 → 開催期間 → コストの存在 → **日跨ぎ（`sys_player.last_login_at` と `calcGameDayStart()` の比較。`last_login_at` の方が小さければ 1700）**。
2. `executeWithTransaction` の中（sys とシャードを 1 回でコミット）: 進行の取得または作成 → 日次リセットの判定 → 日次の上限 → コストの消費 → 抽選 → 付与 → 次のステップの計算 → 進行の更新 → 履歴の保存 → 応答の組み立て。

コールバック・flush の中で失敗すると、全接続をロールバックする（消費だけ残らない。G-F8・整合）。ただし、**COMMIT の途中での失敗は、この保証の対象外**：`UseCaseTrait` は system → shard の順に接続を個別に COMMIT するため、先に確定した接続は戻らない（既知の制約。部分コミットの復旧手順の文書を参照）。ロールバックの実挙動は実行して確かめていない（未確認）。

## 3. POST /api/auth/login（`trx_gacha_list` の追加）

既存の契約（ミドルウェア `maintenance`・`auth.token`・`idempotency`・`player.lock`、入力なし、エラー、冪等・排他）は [title-to-home の api.md](../title-to-home/api.md) 6 節のとおり。**ここには複製しない。既存の項目は変えない。**

### 3.1 追加する項目

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| trx_gacha_list | array | 不可（無いときは `[]`） | プレイヤーごとのガチャの状態。要素は 3.2 節。**キーは常に出る**（`information_list` と同じ） |
| daily_reset_at | string | 不可 | **プレイヤーの `trx_gacha` の行の `daily_reset_at` の最大値を返す**（規則は 3.1 節）（login が区切りを過ぎた行を今日の区切りに更新する。draw で作られた行は now を持ちうるので、返す値が今日の区切りとは限らない。3.3 節）。**プレイヤーの `trx_gacha` の行が 1 つも無いときだけ**、`calcGameDayStart()` を返す（この場合だけ計算値）。表示・参考の値で、日跨ぎの判定の基準ではない（判定はサーバー。4 節） |

`HomeResponse::toArray()`（読んだ）の末尾に足す。`updated_resources` は使わない（login は現在値の全量を返す。title-to-home のとおり）。

### 3.2 trx_gacha_list の要素（U1 の答え）

1 要素 = 1 ガチャ。**開催中のガチャごとに 1 要素**を返す（7 節。行が無いガチャは既定値）。**開催中の判定**は、draw の検証（`GachaValidationService`）と同じにする: (1) `mst_gacha.is_active` が真、(2) 期間の内側（`ClockUtility::now()` で `start_at` 以後・`end_at` 以前）、(3) **イベントに入っているガチャは、`mst_gacha` の期間ではなくイベントのプレイ期間（`EventPeriodResolver::resolve(GACHA, mst_gacha_id)` の開始・終了）で判定する**（無ければ `mst_gacha` の期間）。列挙できることは 7 節で確かめた（読んだ）。要素の並びは `mst_gacha_id` の昇順（クライアントは並びに依存せず `mst_gacha_id` で引く）。

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| mst_gacha_id | string | 不可 | `mst_gacha.id` |
| current_step | int | 不可 | 現在のステップ番号。ステップ式でない・行が無いときは 1 |
| daily_draw_count | int | 不可 | login の更新後の本日の引いた回数（区切りを過ぎた行は login が 0 に更新済み。3.3 節）。行が無いときは 0 |
| total_draw_count | int | 不可 | 累計の引いた回数。行が無いときは 0 |
| is_delete | bool | 不可 | 論理削除の印（既存の `trx_*_list` と同じ。`toResponseArray` が真偽値にそろえる。行が無いときは false） |

- 型は `TrxGacha` の `casts`（`current_step`・`daily_draw_count`・`total_draw_count` が integer、`is_delete` が boolean。読んだ）に合わせる。
- **返さない項目**: `sys_player_id`（既存の trx と同じく除く）、`daily_reset_at`・`total_reset_at`（サーバーの内部の判定用。形式が `Y-m-d H:i:s` の文字列で、`TrxGacha` は日時の整形（`getDates()`）を持たず ISO 8601 にならない。クライアントが「リセット済みか」を自前で判定しないために出さない。判定の結果は `daily_draw_count` に含めて返す（`daily_reset_at` の日付は `daily_reset_at` で返す））、`created_at`・`updated_at`。
- 日次の上限（`daily_limit`）は**応答に入れない**。マスター（`mst_gacha`）の値で、配られたマスターから読む（G の責務。overview 2 節）。

### 3.3 日次のリセットの扱い（login）

- login は、**その日の最初の login のとき、区切りを過ぎた `trx_gacha` の行を更新する**（人の決定）: `daily_reset_at` を今日の区切り（`calcGameDayStart()`）に、`daily_draw_count` を 0 に戻す。これは login の**書き込み**で、同じ login のトランザクション内（`HomeUseCase` の既存の書き込みと同じ `executeWithTransaction`。shard の書き込み）で行う。対象は**区切りを過ぎた既存の行だけ**で、**login は行を作らない**（行が無いガチャは、7 節のとおり既定値で返す）。同じ日の 2 回目以降の login は、`daily_reset_at` がすでに今日の区切り以上なので更新しない。
- 前の決定（login は読むだけで書かない・区切りを過ぎた行はメモリ上で 0 にして返すだけ）は取り消した。`trx_gacha_list` の `daily_draw_count` は更新後の値を返す（読み替えはしない）。
- トップレベルの `daily_reset_at` は、プレイヤーの `trx_gacha` の全行（論理削除済みを除く）の `daily_reset_at` の**最大値**（最も新しい値）。行が 1 つも無いときは `calcGameDayStart()`。
  - 理由: login は区切りを過ぎた行を今日の区切りに更新するが、draw の `checkAndResetDaily` は `daily_reset_at` に now を書く。そのため、draw した行は区切りと違う値になりうる。全行が区切りにそろうとは限らないので、最大値を取る（人の決定。案 1）。
  - 未決: 全行を区切りにそろえる案（draw の書き込みを区切りにする）は、この決定の後に `design-change` で取り上げる。
- 判定は draw と同じ: 行の `daily_reset_at` が、いまのゲーム内日付の開始（`ClockUtility::calcGameDayStart()`）より前（または null）なら更新する（`GachaProgressService::checkAndResetDaily`。読んだ）。判定の部品を login と draw で**共通にする**（判定が食い違わないように。実装は S3）。draw の `checkAndResetDaily` は残す（login で更新済みなら何もしない）。日跨ぎの判定（1700。`sys_player.last_login_at` と区切りの比較。4 節）は変えない。
- `total_draw_count` は区切りでリセットしない（読んだ範囲では日次のリセットだけ。`total_reset_at` のリセットは現行コードで見つけていない。**累計のリセットがあるかは未確認**）。

例:

```json
{
  "trx_gacha_list": [
    { "mst_gacha_id": "gacha_001", "current_step": 2, "daily_draw_count": 1, "total_draw_count": 11, "is_delete": false },
    { "mst_gacha_id": "gacha_002", "current_step": 1, "daily_draw_count": 0, "total_draw_count": 0, "is_delete": false }
  ],
  "daily_reset_at": "2026-12-24T00:00:00+00:00"
}
```

## 4. 日付の区切り（U2。次の区切り）

**決定**: クライアントは `DAY_START_TIME` を持たない（区切りの時刻を計算しない）。日付の区切りをまたいだ後の操作（draw）は、サーバーが日跨ぎのエラー（1700）を返す。クライアントはそのエラーを受けたら、その画面でログインのシーケンスを呼び直す。

| 項目 | 型 | null | 書式 |
| --- | --- | --- | --- |
| daily_reset_at | string | 不可 | ISO 8601（`toIso8601String()` と同じ。例 `2026-12-24T00:00:00+00:00`）。**プレイヤーの `trx_gacha` の行の `daily_reset_at` の最大値を返す**（規則は 3.1 節）（login が区切りを過ぎた行を今日の区切りに更新する。draw で作られた行は now を持ちうるので、返す値が今日の区切りとは限らない。3.3 節）。**プレイヤーの `trx_gacha` の行が 1 つも無いときだけ**、`calcGameDayStart()` を返す（この場合だけ計算値）（行が無いガチャだけ計算値） |

- 出る場所: login の応答（3.1 節。トップレベル）と、draw の応答の `trx_gacha.daily_reset_at`（2.3 節。引いた後の値）。
- 使い方: 日跨ぎの判定の基準ではない（draw の Post に入れない）。**クライアントは区切りの時刻を計算せず、端末の時刻とも比べない。**日跨ぎはサーバーが 1700 で知らせる。
- 値の基準: 更新の値（今日の区切り）に使う `calcGameDayStart()` はサーバー時刻（`ClockUtility`）の「いまのゲーム内日付の開始」（読んだ）。`DAY_START_TIME`（`config('nexus-core.day_start_time')`。既定 `00:00:00`）が変わっても同じ式で追従する。書式の根拠: 既存の応答の日時は `toResponseArray()` が ISO 8601 にそろえる方針（`_BaseModel`。読んだ）。タイムゾーンのオフセットの実際の値は**未確認**（`+00:00` は例で、実測していない。9 節 A10）。
- 理由: (1) 区切りは `DAY_START_TIME` で変えられるので、クライアントが定数を持つと食い違う。(2) 端末時刻のずれに依存せず、判定をサーバーに一本化できる（9 節 A2 の端末時刻のずれは、この方式では問題にならない）。(3) ガチャ専用でなく、ログインボーナスの配布（同じ区切り）にも同じ値が使える。

### 日跨ぎの判定の仕組み（人の決定）

- サーバーが、`sys_player.last_login_at`（login のときに更新される値。title-to-home の決定）と、いまの区切りの開始（`ClockUtility::calcGameDayStart()`。今日の日跨ぎ日時）を比べる。**`last_login_at` の方が小さければ**業務エラー `DAY_CHANGED`（1700。HTTP 299）を返す。`last_login_at` が区切り以上なら通す。draw の Post に値は要らない。
- 1700 は BEGIN の前（検証。2.6 節）に判定するので、**書き込みは起きない**（消費・進行・履歴とも残らない）。
- 冪等: 1700 は既存の業務エラーと同じ扱い。**299 の応答は冪等キーで保存される**（M1 の決定。2.1 節）。したがって、クライアントは login を呼び直した後、**新しい冪等キー**で draw を再送する（同じキーを使うと保存された 1700 が返る）。
- draw が成功した応答の `trx_gacha.daily_reset_at` は、引いた後の値（`calcGameDayStart()`）。参考の値で、次の draw には使わない。
- **日次の回数の数え方は、この設計では変えない**。区切りをまたいだ draw では、サーバーの `checkAndResetDaily`（日次の回数を 0 から数え直す。2.6 節・3.3 節）は現行のままで、判定に使う日跨ぎの比較（1700）が先に働くだけである。
- login の応答の `daily_reset_at` は、行の `daily_reset_at` の最大値（3.1 節。計算で作らない）。行が 1 つも無いときだけ `calcGameDayStart()` を返す。login は、その日の最初の login で区切りを過ぎた行を更新する（3.3 節）。
- 仮置きの項目: エラーの番号 1700・名前 `DAY_CHANGED`、検証の順序（コストの存在の後・BEGIN の前）は既存の決定どおり。

## 5. U7: 現行の draw に掛かっているミドルウェア（読んだ範囲）

確かめ方は「読んだ」のみ（実行していない）。

| 項目 | 結果 | 根拠 |
| --- | --- | --- |
| メンテナンス | 掛かる | 外側の group `['maintenance', 'platform', 'master.version']` の中（`api/routes/api.php`） |
| 認証（`auth.token`） | 掛かる | draw は `['auth.token', 'idempotency', 'player.lock']` の group の中 |
| 冪等（`idempotency`） | 掛かる（**ヘッダーを付けたときだけ有効**） | 同上。ヘッダーが無いと素通し（title-to-home の api.md 1 節） |
| プレイヤーロック（`player.lock`） | 掛かる | 同上 |
| エラー応答の整形（299） | 掛かる | `GachaController::draw` が `$this->execute(...)` で包む。`GameException` が 299 になる（`_BaseController`。読んだ） |
| トランザクション | 掛かる | `DrawUseCase` の `executeWithTransaction`（検証 3 つはトランザクションの外。2.6 節） |
| ミドルウェアの個別のテスト | **未確認** | draw 専用のテスト（冪等 HIT・ロックの競合・299 の保存）を、この設計で読んでいない。299 も保存される（title-to-home の記述。読んだ。実測は未確認） |
| 冪等の保存が draw の応答（`updated_resources` を含む）を保存するか | **未確認** | `idempotency` は 2xx を保存する（title-to-home の記述）が、draw の実応答で確かめていない |
| `platform` ミドルウェア（`X-Platform` の要否）が draw に及ぼす影響 | **未確認** | group に入っているが、draw が `X-Platform` を使うかは読んでいない。コストのダイヤの消費で platform を使うかは `DiamondBalanceInterface` の実装次第（未確認） |
| Redis 不達時の冪等ミドルウェアの挙動 | **未確認** | title-to-home の api.md にも「未確認」とある |

結論: **冪等・プレイヤーロック・エラー応答は、ルートの定義と UseCase の読みでは draw に掛かっている。追加のミドルウェアは足さない。** クライアントがキーを付ける運用（2.1 節）が前提。残りは S3 のテストで確かめる（9 節 A3）。

## 6. U9: 開催期間の時計

- サーバーの判定は `ClockUtility::now()`（`GachaValidationService::validateGachaPeriod`。読んだ）。開始は `NOW >= start_at`、終了は `NOW <= end_at`。イベントに入っているガチャは、ガチャ自身の期間ではなくイベントのプレイ期間（`EventPeriodResolver`）で判定する（読んだ）。login の `trx_gacha_list` も同じ判定で「開催中」を決める（3.2・7 節）。
- **一覧の基準**（クライアント）: クライアントは**配られたマスターの期間**（`start_at`・`end_at`）と**サーバーの応答**で判断する。具体的には、
  - 画面に出すガチャは、login の `trx_gacha_list`（サーバーが「開催中」と判定した一覧。7 節）に含まれるものに限る。マスターに行があるのに `trx_gacha_list` に無いガチャは、出さない。
  - 端末の時刻だけで「開催中」と判定しない。`end_at` の近くでは、端末とサーバーのずれで食い違うので、最終的な判定は draw の 19003 に任せる（クライアントは 19003 のとき、その行を、保持している一覧の対象からローカルで外す。一覧を取り直す手段は login だけで、ログインボーナスなどの副作用があるため取り直さない。次の login で一覧は正しくなる。クライアント設計 4-4・G-U2 の決定）。
- イベントに入っているガチャの期間は、マスターの `mst_gacha` の期間だけからは決まらない（イベントの期間が優先）。**配られたマスターでクライアントがイベントの期間を読めるかは未確認**。この点からも、一覧の基準は `trx_gacha_list` に寄せる（サーバーはイベントの期間を含めて開催中を判定して返す）。
- `ClockUtility::now()` は、初期化していればリクエストの開始時の固定値、していなければ実時刻（`ClockUtility`。読んだ）。HTTP ミドルウェアで初期化しているかは**未確認**（`api/app` と `bootstrap` では呼び出しを見つけられなかった）。判定が「リクエスト内で固定」か「呼ぶたびに実時刻」かは、挙動の確認が要る（9 節 A4）。

## 7. U10: `trx_gacha` が無いプレイヤーの状態

**決定: サーバーが既定値で返す**（クライアントは補わない）。

- 返す対象: 開催中のガチャ（3.2 節の判定。`is_active` ＋ 期間（イベントに入っていればイベントのプレイ期間））すべて。`trx_gacha` の行が無いガチャは、既定値（`current_step` = 1、`daily_draw_count` = 0、`total_draw_count` = 0、`is_delete` = false）の要素にする。**login で行は作らない**（3.3 節。更新するのは区切りを過ぎた既存の行だけ。初回の draw のとき `findOrInsertProgress` が既定値と同じ値で作る。読んだ）。
- 理由:
  1. 既定値（ステップ 1・回数 0）は、サーバーの `findOrInsertProgress` が持つ値。クライアントが同じ既定値を持つと、サーバーの変更で食い違う。
  2. 「行が無い」と「開催していない」をクライアントが区別する必要がなくなる（画面に出すのは `trx_gacha_list` の要素だけ。6 節）。
  3. クライアントの責務を増やさない（overview の方針）。
- 開催中でないガチャ（期間外・`is_active` 偽）の行は返さない（返す量を抑える。期間外のガチャの状態は画面に出さない）。
- **列挙の方法（確定。読んだ）**: ガチャのマスターの全件は `MstGachaRepository::queryOrMemory()`（基底 `_BaseMstRepository`。全行を読んで Redis とメモリにキャッシュ。`MstGachaRepository` 自身に一覧の関数は無いが、基底のこれで全件が取れる）で得る。各行に `is_active` を見て、`EventPeriodResolver::resolve(EventContentType::GACHA, mst_gacha_id)`（`GachaValidationService::validateGachaPeriod` と同じ呼び方）でイベントの期間を引き、無ければ `mst_gacha` の `start_at`・`end_at` を使い、`ClockUtility::now()` と比べる。根拠: `api/app/Repositories/Master/MstGachaRepository.php`、`packages/nexus-core/src/Repositories/Master/_BaseMstRepository.php`、`api/app/Domain/Gacha/Services/GachaValidationService.php`、`api/tests/Feature/Event/EventPeriodResolverTest.php`（`resolve` の使い方・イベントに入っていないと null）。**確かめた結果は「列挙できる」なので、縮小案（行があるガチャだけ返す）は採らない**（クライアントが既定値を補う責務は持たない）。
- 実装の未確認: 上は読んだ範囲で、実行していない。件数が多いときの性能、`resolve` を 1 件ずつ呼ぶコスト（リゾルバーはリクエストごとにマスターを持つ。`EventPeriodResolverTest` の記述）は S3 で確かめる（9 節 A5）。

## 8. 変更が要るもの（S3 に渡す）

| # | 対象 | 内容 |
| --- | --- | --- |
| C1 | login の Response | `HomeResponse` に `trx_gacha_list`・`daily_reset_at`（`trx_gacha` の行の最大値。行が 1 つも無いときだけ `calcGameDayStart()`）を足す。既存のキーは変えない |
| C2 | 日次判定の共通部品 | `checkAndResetDaily` の判定を login でも使える形にする（login は判定が真の行を更新する）。draw と login で式が一致すること |
| C3 | 開催中のガチャの列挙 | 7 節（`queryOrMemory()` の全件に `is_active`・期間（イベント優先）の判定を掛ける。判定は draw の検証と部品を共通にする） |
| C4 | `TrxGacha` の `toResponseArray` | `daily_reset_at`・`total_reset_at` を応答に出さない（3.2 節） |
| C5 | テスト | login の `trx_gacha_list`（行あり・行なし・区切りの前後）、`daily_reset_at`（行がある場合は行の最大値、行が 1 つも無い場合は `calcGameDayStart()`。`DAY_START_TIME` の変更。区切りの前後）、draw の 299（19001〜19004 など）・冪等 HIT・ロックの競合 |
| C7 | 日次・累計の回数の二重加算 | 現行は `GachaProgressService::updateProgress` が日次の回数に +1、累計の回数に `+ drawCount` をし、`DrawUseCase` の応答が `getDailyDrawCount() + 1` と `getTotalDrawCount() + drawCount` をさらに足す（読んだ。日次は DB の c+1 に対し応答は c+2。累計は 10 連で DB より 10 多い）。加算を 1 か所（`updateProgress` の後の値）にし、応答は加算後の値をそのまま返す。テストで DB と応答の一致（日次・累計の両方、1 回と 10 回の引き）を確かめる。日次の上限は境界を確かめる（残り 1 回で 10 連は 19004、残り 10 回で 10 連は通る）。**累計を含める追記は design-change（2026-12-24）で、この行が正**
| C6 | `GachaDrawException` の変換 | `GachaDrawException` を `GameException`（19007・19008 ほか。2.4 節）に変換する。現行は変換が無く、19006〜19010 は投げる箇所が無い（読んだ） |
| C9 | 日跨ぎの判定の追加 | (1) Post の項目は足さない（`DrawRequest` は変えない）。(2) `packages/nexus-login/src/Exceptions/LoginErrorCode.php` を新設し `DAY_CHANGED = 1700` を置く（nexus-login の範囲 1700〜1799）。`GameErrorCode` には `const DAY_CHANGED = LoginErrorCode::DAY_CHANGED;` の参照だけを足す。(3) コストの存在の後・BEGIN の前の検証で、`sys_player.last_login_at`（`SysPlayer` から読む）と `calcGameDayStart()` を比べ、`last_login_at` の方が小さければ 1700（4 節）。(4) draw の応答に `trx_gacha`（`daily_reset_at` を含む。`updated_resources` の外側）を足す。(5) login の `daily_reset_at` を返す（C1。C10 で DB の値を更新する）。(6) テスト: `last_login_at` が区切り以上で通る・区切りより前だと 1700（書き込みなし）・1700 が冪等で保存される・応答の値が引いた後の値 |
| C10 | login で日次のリセットを永続化する | login で、区切りを過ぎた `trx_gacha` の行の `daily_reset_at`（今日の区切りへ）と `daily_draw_count`（0 へ）を更新する（3.3 節。同じ login の `executeWithTransaction` の中。shard の書き込み。行は作らない）。テスト: (1) 区切りを過ぎた行が login で更新され、`trx_gacha_list` の `daily_draw_count` が 0・`daily_reset_at` が今日の区切りになる、(2) 行が無いときに行を作らない（既定値で返し、`daily_reset_at` は `calcGameDayStart()`）、(3) 同じ日の 2 回目の login で更新しない（`updated_at` なども変わらない）、(4) 区切りの前（更新しない）・後（更新する）の境界、(5) 更新後に draw の `checkAndResetDaily` が何もしない |

**draw の API の契約は変える**（C9 の変更）。(1) 業務エラー `DAY_CHANGED`（1700）を新たに返す（299）。(2) 応答に外側の `trx_gacha`（単数）を足す。Post（リクエスト）は変えない。現行の実装には両方とも無い（S3 で実装する）。

## 9. 未解決点・未確認

| # | 内容 | 扱い |
| --- | --- | --- |
| A1 | `trx_gacha` を `updated_resources` に出すか（2.5 節。既定案は出さない） | S3 の前に人が決める。出す場合は設計を直す |
| A2 | 端末時刻のずれへの対処（U2） | **決定（閉じる）**: クライアントは区切りの時刻を計算せず、端末時刻とも比べない。日跨ぎはサーバーが 1700 で返し、クライアントは login を呼び直す（4 節）。判定はサーバーが `last_login_at` で行う（4 節）。 |
| A3 | draw の冪等・ロックの実挙動（5 節の未確認の項目）。**業務エラー（299）も保存される**（title-to-home の冪等の表の記述を根拠。読んだ。実測はしていない。未確認）。失敗後の再試行は新しい冪等キー、通信失敗の再送だけ同じキー | S3 のテストで確かめる |
| A4 | `ClockUtility::now()` の初期化の有無（6 節） | S3 で確かめる |
| A5 | 開催中のガチャの列挙（7 節。`queryOrMemory()` ＋ `EventPeriodResolver` で列挙できると**読んだ**。確定）。残りは性能と実挙動 | S3 で確かめる（縮小案は採らない） |
| A6 | `next_step_info.draw_count` の JSON の型、ループ・最終ステップでの `next_step_info` の挙動（2.3 節） | S3 のテストで確かめる |
| A7 | 19006〜19010 の出る箇所（パッケージ側）、`DIAMOND_NOT_ENOUGH`・`ITEM_NOT_ENOUGH` の数値 | S3 で確かめる。クライアントの文言（G-F9）は S4 |
| A8 | 累計（`total_draw_count`・`total_reset_at`）のリセットの有無（3.3 節） | S3 で確かめる。有るなら応答の扱いを足す |
| A9 | 確定枠の候補のマスター（現行名 `mst_gacha_step_bonus_content`。overview の旧名 `mst_gacha_step_guaranteed_candidate` は現行に無い）が配信の対象か（overview の U11）。db.md は「読んだ範囲では対象（未確認）」 | 配信の実行で確かめる（S3）。overview の表名の直しは人が決める |
| A10 | `daily_reset_at` のタイムゾーンのオフセットの実際の値（4 節） | S3 のテストで確かめる |
| A11 | 日跨ぎの判定の実装の場所（draw の検証のどこで `sys_player.last_login_at` を読むか。`SysPlayer` の取得を検証の前に足すか） | S3 で確かめる |
| A12 | `last_login_at` の更新は login だけ（title-to-home の決定）であることの確認。ほかの API が更新すると、日跨ぎを見逃す | S3 の前に確認する |
