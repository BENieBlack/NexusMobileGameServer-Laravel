# ガチャ API 設計（S2）

機能 `gacha` のサーバー API 設計。**新しいエンドポイントは作らない**（`gacha/list` は作らない。人の決定）。既存の `POST /api/gacha/draw` を確定し、`POST /api/auth/login` の応答に `trx_gacha_list` と最後の区切りの時刻（`daily_last_reset_at`）を足す。

- 全体設計: `Nexus/docs/design/gacha/overview.md`（Nexus リポジトリ。マージ済み）。要件: `Nexus/docs/requirements/gacha.md`（要件の ID は G-F1 などで指す。決定は複製しない）
- DB: [db.md](db.md)（同時に書いている。この文書は db.md の内容に依存しない範囲で書く）
- login・認証・共通ヘッダー・冪等・排他・エラーの形の共通事項: [title-to-home の api.md](../title-to-home/api.md)（1 節・6 節。**ここには複製しない**）。login の項目の確定の書き方: [home-player-info の api.md](../home-player-info/api.md)
- 確かめ方の凡例: 「読んだ」= コードを読んだだけ（実行していない）。「未確認」= 読んでも実行しても確かめていない。**この文書の作成では、コードの実行（テスト・API 呼び出し・artisan）は一切行っていない。** 「実行」と書いた項目は無い。

## 1. 結論

| 項目 | 結論 |
| --- | --- |
| 新しい API | なし |
| `POST /api/gacha/draw` | 現行の契約をそのまま確定する（2 節）。項目・エラーの変更は無い。**ただし応答の外側に `trx_gacha`（単数。値は 1 つのオブジェクト）を足す**（2.3 節）。`updated_resources` に `trx_gacha` は入らない（2.5 節。Q5 の決定） |
| `POST /api/auth/login` | 応答に **`trx_gacha_list`**（配列。開催中のガチャごとに 1 要素。3.2・7 節で確定）と **`daily_last_reset_at`**（文字列。最後に日次の回数をリセットした区切りの時刻）を足す（3 節）。既存の項目は変えない |
| U1 | 3.2 節で確定（項目の形） |
| U2（サーバー側） | **`daily_last_reset_at` を返す。次の区切りを求める方法は未決**（`DAY_START_TIME` をクライアントが持つか、サーバーが次の区切りを返すか。4 節・9 節 A2） |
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

入力不正は 422（Laravel 標準。`{"message", "errors": {...}}`）。

### 2.3 Response

`DrawResponse::toArray()`（読んだ）。すべてのキーが常に出る。キーは snake_case。

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| prize_list | array | 不可 | 景品の配列（抽選の順。要素は下表。`draw_count` と同じ件数） |
| current_step | int | 不可 | 引いた後の現在のステップ番号（ステップ式でないガチャでは、引く前の値のまま。初回は 1） |
| daily_draw_count | int | 不可 | 本日（区切りで数える）の引いた**回数**。10 連は 10 回（Q2 の決定。`total_draw_count` と同じく `draw_count` 分を足す）。**応答の値は、引いた後の DB の値と一致させる契約**（現行は日次を操作 1 回につき +1 とし、さらに応答で二重に加算して DB より 1 多く返る。読んだ。S3 で 10 連の数え方とともに直す。8 節 C7） |
| total_draw_count | int | 不可 | 累計の引いた回数。10 回引くと +10。**応答の値は、引いた後の DB の値と一致させる契約**（現行は二重に加算されて DB より 10 多く返る。読んだ。S3 で直す。8 節 C7） |
| has_next_step | bool | 不可 | 次のステップがあるか（`next_step_info` が null でないときだけ true） |
| next_step_info | object | **null 可** | ステップ式で次のステップがあるときだけ入る。`{ "step_number": int, "draw_count": int }`（下の注） |
| updated_resources | object | 不可 | 2.5 節 |
| trx_gacha | object | 不可 | 引いたガチャの進行（Q5 の決定。**単数・値は 1 つのオブジェクト**。`_list` は付けない。`updated_resources` の**外側**に置く）。項目は下の `trx_gacha` の表 |

`trx_gacha` の要素（login の `trx_gacha_list` の要素と同じ形。3.2 節）:

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| mst_gacha_id | string | 不可 | 引いたガチャの `mst_gacha.id`（リクエストの値） |
| current_step | int | 不可 | 引いた後の現在のステップ番号（上の `current_step` と同じ値） |
| daily_draw_count | int | 不可 | 引いた後の本日の回数（上の `daily_draw_count` と同じ値） |
| total_draw_count | int | 不可 | 引いた後の累計の回数（上の `total_draw_count` と同じ値） |
| is_delete | bool | 不可 | 論理削除の印（通常 false） |

- 上の 3 項目（`current_step`・`daily_draw_count`・`total_draw_count`）は、`trx_gacha` の中と同じ値を、既存の互換のため残す（項目は変えない）。2 か所の値は同じ引いた後の値から作り、食い違わせない（S3 のテストで確かめる）。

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
- 日時を返さない。**区切りの時刻は draw の応答には入れない**（4 節。login で受ける）。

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
  "updated_resources": { "trx_item_list": [ { "mst_item_id": "potion", "free_amount": 4, "paid_amount": 0, "is_delete": false } ] },
  "trx_gacha": { "mst_gacha_id": "gacha_001", "current_step": 1, "daily_draw_count": 1, "total_draw_count": 1, "is_delete": false }
}
```

### 2.4 エラー

業務エラーは HTTP **299**、`{"error_code": int, "message": string}`（`_BaseController::execute()`。title-to-home の api.md 1 節「エラーの形」のとおり。本番では `message` が固定文言になる）。コード 19001〜19010 は `GameErrorCode`（読んだ）。「どこで出るか」は `GachaValidationService`・`GachaCostService`・`DrawUseCase`（読んだ）の範囲。

| error_code | 定数 | 意味・出る条件 |
| --- | --- | --- |
| 19001 | GACHA_NOT_FOUND | `mst_gacha_id` のマスターが無い |
| 19002 | GACHA_INACTIVE | マスターはあるが `is_active` が偽 |
| 19003 | GACHA_NOT_AVAILABLE | 開催期間の外（開始前・終了後）。イベントに入っているガチャはイベントのプレイ期間で判定する |
| 19004 | GACHA_DAILY_LIMIT_EXCEEDED | 日次の上限（`daily_limit` が 0 より大きい）に達している。回数は「操作の回数」で数える |
| 19005 | GACHA_COST_NOT_FOUND | 指定した `draw_count` のコストのマスターが無い。コストの種類が不明（`diamond` `paid_diamond` `item` 以外）・`item` なのに `cost_mst_id` が無いときも同じコード |
| 19006 | GACHA_STEP_NOT_FOUND | ステップのマスターが見つからない。**現行では出ない**（定義のみ。`api/app`・`packages` で投げる箇所が見つからない。読んだ）。出すかは S3 で決める |
| 19007 | GACHA_CANDIDATE_NOT_FOUND | 選んだ候補が存在しない。**現行では出ない**（パッケージは `GachaDrawException`（`CODE_INVALID_CANDIDATE`）を投げるが、`GameException` への変換が無い。読んだ）。**S3 で出すようにする**（8 節 C6） |
| 19008 | GACHA_CANDIDATE_REQUIRED | 候補の選択が必要なのに `selected_candidate_id` が無い。**現行では出ない**（`GachaDrawException`（`CODE_MISSING_CANDIDATE_ID`）のまま。変換が無い。読んだ）。**S3 で出すようにする**（8 節 C6） |
| 19009 | GACHA_INVALID_DRAW_COUNT | 回数が不正。**現行では出ない**（投げる箇所が見つからない。`draw_count` は FormRequest で 1・10 に絞られるので、通常は 422 が先。読んだ） |
| 19010 | GACHA_NO_PRIZES_AVAILABLE | 抽選できる景品が無い（マスターの不整合）。**現行では出ない**（`GachaDrawException`（`CODE_NO_PRIZES` など）のまま。読んだ。S3 で変換を決める） |

- 「現行で出る」のは 19001〜19005 の 5 つ（`GachaValidationService`・`GachaCostService`。読んだ）。19006〜19010 は定義だけで、投げる箇所が見つからない（読んだ。実行はしていない）。
- **`GachaDrawException` を `GameException` に変換する箇所が無い**ので、現行では抽選の失敗（候補の未指定など）が 299 の業務エラーにならず、別の経路（未処理の例外）で返ると読める（**実挙動は未確認**）。S3 で `GachaDrawException` を `GameException`（19007・19008 ほか）に変換する（8 節 C6）。変換するまで、クライアントは 19007・19008 を前提にしない。

ガチャのコード以外に出うるもの（既存のコード。クライアントは `error_code` で分ける）:
- 足りない: ダイヤは `DIAMOND_NOT_ENOUGH`、アイテムは `ITEM_NOT_ENOUGH`（`BusinessLogicException`。`GachaCostService`。読んだ。数値は `GameErrorCode` で確かめる。この文書では未確認）。G-F9 のクライアントの文言は、これらも含めて S4 で決める。
- 409(40900)（二重処理中）・503(50300)・401・503（メンテ）・422: title-to-home の api.md 1 節のとおり。

### 2.5 更新リソース（updated_resources）

- 書く: コストの消費で `trx_diamond`（ダイヤ消費）または `trx_item`（アイテム消費）。景品の付与は、現行の景品の種類 `item`・`unit`・`equipment` に限る（`mst_gacha_prize` / `mst_gacha_step_bonus_content` の `content_type` と `GachaPrizeService` の配送先を読んだ）。付与で `trx_item`・`trx_unit`・`trx_equipment` が更新されうる。**景品から `trx_wallet`・`trx_stamina` が更新されることは、現行の経路では無い**（読んだ）。進行の更新で `trx_gacha`（ただし `updated_resources` には載らず、応答の外側の `trx_gacha` で返す。下記）、履歴で `log_action_gacha_draw`。
- `updated_resources` に載るのは、`ReturnedAsUpdatedResource` を実装したモデルだけ（許可リスト方式。`UpdatedResources`。読んだ）。現行で実装しているのは `SysPlayer`・`TrxStamina`・`TrxUnit`・`TrxDiamond`・`TrxItem`・`TrxEquipment`・`TrxWallet`（`api/app` の検索。読んだ）。**`TrxGacha` と履歴は実装しておらず、`updated_resources` には載らない。**
- このため、クライアントは **`trx_gacha` を `updated_resources` で更新できない**。**決定（Q5）: `updated_resources` には `trx_gacha` を出さず、応答の外側に `trx_gacha`（単数）を返す**。引いたガチャは必ず 1 つなので、キーも `trx_gacha`（`_list` は付けない）。`TrxGacha` は許可リストに足さない。クライアントは外側の `trx_gacha` と `next_step_info` で更新する。
- 失敗（299・409 など）のときはコミットされないので、`updated_resources` は付かない（読んだ範囲。`executeWithTransaction` がコミット後に付ける）。クライアントは失敗時に所持を取り直す（overview 4.3 の 5）。
- 冪等 HIT の再送は、保存済みの応答（`updated_resources` を含む）をそのまま返す。

### 2.6 トランザクション・順序（読んだ）

1. 検証（トランザクションの外）: マスターの存在・有効 → 開催期間 → コストの存在。
2. `executeWithTransaction` の中（sys とシャードを 1 回でコミット）: 進行の取得または作成 → 日次リセットの判定 → 日次の上限 → コストの消費 → 抽選 → 付与 → 次のステップの計算 → 進行の更新 → 履歴の保存 → 応答の組み立て。

コールバック・flush の中で失敗すると、全接続をロールバックする（消費だけ残らない。G-F8・整合）。ただし、**COMMIT の途中での失敗は、この保証の対象外**：`UseCaseTrait` は system → shard の順に接続を個別に COMMIT するため、先に確定した接続は戻らない（既知の制約。部分コミットの復旧手順の文書を参照）。ロールバックの実挙動は実行して確かめていない（未確認）。

## 3. POST /api/auth/login（`trx_gacha_list` の追加）

既存の契約（ミドルウェア `maintenance`・`auth.token`・`idempotency`・`player.lock`、入力なし、エラー、冪等・排他）は [title-to-home の api.md](../title-to-home/api.md) 6 節のとおり。**ここには複製しない。既存の項目は変えない。**

### 3.1 追加する項目

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| trx_gacha_list | array | 不可（無いときは `[]`） | 開催中のガチャごとの状態（行が無いガチャは既定値）。要素は 3.2 節。**キーは常に出る**（`information_list` と同じ） |
| daily_last_reset_at | string | 不可 | 最後に日次の回数をリセットした区切りの時刻（ISO 8601）。4 節 |

`HomeResponse::toArray()`（読んだ）の末尾に足す。`updated_resources` は使わない（login は現在値の全量を返す。title-to-home のとおり）。

### 3.2 trx_gacha_list の要素（U1 の答え）

1 要素 = 1 ガチャ。**開催中のガチャごとに 1 要素**を返す（7 節。行が無いガチャは既定値）。**開催中の判定**は、draw の検証（`GachaValidationService`）と同じにする: (1) `mst_gacha.is_active` が真、(2) 期間の内側（`ClockUtility::now()` で `start_at` 以後・`end_at` 以前）、(3) **イベントに入っているガチャは、`mst_gacha` の期間ではなくイベントのプレイ期間（`EventPeriodResolver::resolve(GACHA, mst_gacha_id)` の開始・終了）で判定する**（無ければ `mst_gacha` の期間）。列挙できることは 7 節で確かめた（読んだ）。要素の並びは `mst_gacha_id` の昇順（クライアントは並びに依存せず `mst_gacha_id` で引く）。

| 項目 | 型 | null | 説明 |
| --- | --- | --- | --- |
| mst_gacha_id | string | 不可 | `mst_gacha.id` |
| current_step | int | 不可 | 現在のステップ番号。ステップ式でない・行が無いときは 1 |
| daily_draw_count | int | 不可 | **区切りで判定した後の**本日の引いた回数。区切りを過ぎていれば 0（3.3 節）。行が無いときは 0 |
| total_draw_count | int | 不可 | 累計の引いた回数。行が無いときは 0 |
| is_delete | bool | 不可 | 論理削除の印（既存の `trx_*_list` と同じ。`toResponseArray` が真偽値にそろえる。行が無いときは false） |

- 型は `TrxGacha` の `casts`（`current_step`・`daily_draw_count`・`total_draw_count` が integer、`is_delete` が boolean。読んだ）に合わせる。
- **返さない項目**: `sys_player_id`（既存の trx と同じく除く）、`daily_reset_at`・`total_reset_at`（サーバーの内部の判定用。形式が `Y-m-d H:i:s` の文字列で、`TrxGacha` は日時の整形（`getDates()`）を持たず ISO 8601 にならない。クライアントが「リセット済みか」を自前で判定しないために出さない。判定の結果は `daily_draw_count` に含めて返す）、`created_at`・`updated_at`。
- 日次の上限（`daily_limit`）は**応答に入れない**。マスター（`mst_gacha`）の値で、配られたマスターから読む（G の責務。overview 2 節）。

### 3.3 日次のリセットの扱い（login）

- login は**読むだけで書かない**（ガチャの行を作らない・更新しない。title-to-home の login が書くものは増えない）。区切りを過ぎている行は、**メモリ上で `daily_draw_count` を 0 にして返す**だけで、DB の `daily_draw_count`・`daily_reset_at` は draw のときまで更新しない。
- 判定は draw と同じ: 行の `daily_reset_at` が、いまのゲーム内日付の開始（`ClockUtility::calcGameDayStart()`）より前（または null）なら 0（`GachaProgressService::checkAndResetDaily`。読んだ）。判定の部品を login と draw で**共通にする**（判定が食い違わないように。実装は S3）。
- `total_draw_count` は区切りでリセットしない（読んだ範囲では日次のリセットだけ。`total_reset_at` のリセットは現行コードで見つけていない。**累計のリセットがあるかは未確認**）。

例:

```json
{
  "trx_gacha_list": [
    { "mst_gacha_id": "gacha_001", "current_step": 2, "daily_draw_count": 1, "total_draw_count": 11, "is_delete": false },
    { "mst_gacha_id": "gacha_002", "current_step": 1, "daily_draw_count": 0, "total_draw_count": 0, "is_delete": false }
  ],
  "daily_last_reset_at": "2026-12-24T00:00:00+00:00"
}
```

## 4. 区切りの時刻をクライアントへ伝える（U2 のサーバー側）

**決定（Q4）: 最後の区切りの時刻を返す。** login の応答に `daily_last_reset_at` を足す（次の区切りの時刻を返す案は採らない）。

| 項目 | 型 | null | 書式 |
| --- | --- | --- | --- |
| daily_last_reset_at | string | 不可 | ISO 8601（`toIso8601String()` と同じ。例 `2026-12-24T00:00:00+00:00`）。最後に日次の回数をリセットした区切りの時刻（値は、その区切りの時刻） |

- 値: `ClockUtility::calcGameDayStart()`（「いまのゲーム内日付の開始」。読んだ）。`DAY_START_TIME`（`config('nexus-core.day_start_time')`。既定 `00:00:00`）が変わっても同じ式で追従する。
- **次の区切りを求める方法は未決**（U2 の答えの残り。9 節 A2）。案は 2 つ: (1) クライアントが `DAY_START_TIME` を持ち、`daily_last_reset_at` に 1 日を足す、(2) サーバーが次の区切りを別の項目で返す。(1) は定数が食い違いうる。S4 の前に決める。
- 書式の根拠: 既存の応答の日時は `toResponseArray()` が ISO 8601 にそろえる方針（`_BaseModel`。読んだ）。同じ書式にする。タイムゾーンのオフセットの実際の値（サーバーの設定）は**未確認**（`+00:00` を例に書いたが実測していない）。クライアントはオフセット付きの文字列として解釈する。
- 時計: 値の基準は端末ではなくサーバー時刻（6 節）。端末時刻のずれは S4 で扱う（サーバーの `Date` ヘッダーやサーバー時刻の応答は、この設計では足さない。必要なら 9 節 A2）。
- **サーバーはログインし直しの契機を強制しない**（クライアントが区切りを過ぎても draw を呼べば、サーバーは新しい日として判定する。draw 側の検証で日次の回数が 0 から数え直される）。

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
  - 端末の時刻だけで「開催中」と判定しない。`end_at` の近くでは、端末とサーバーのずれで食い違うので、最終的な判定は draw の 19003 に任せる（クライアントは 19003 のときに一覧を取り直す）。
- イベントに入っているガチャの期間は、マスターの `mst_gacha` の期間だけからは決まらない（イベントの期間が優先）。**配られたマスターでクライアントがイベントの期間を読めるかは未確認**。この点からも、一覧の基準は `trx_gacha_list` に寄せる（サーバーはイベントの期間を含めて開催中を判定して返す）。
- `ClockUtility::now()` は、初期化していればリクエストの開始時の固定値、していなければ実時刻（`ClockUtility`。読んだ）。HTTP ミドルウェアで初期化しているかは**未確認**（`api/app` と `bootstrap` では呼び出しを見つけられなかった）。判定が「リクエスト内で固定」か「呼ぶたびに実時刻」かは、挙動の確認が要る（9 節 A4）。

## 7. U10: `trx_gacha` が無いプレイヤーの状態

**決定: サーバーが既定値で返す**（クライアントは補わない）。

- 返す対象: 開催中のガチャ（3.2 節の判定。`is_active` ＋ 期間（イベントに入っていればイベントのプレイ期間））すべて。`trx_gacha` の行が無いガチャは、既定値（`current_step` = 1、`daily_draw_count` = 0、`total_draw_count` = 0、`is_delete` = false）の要素にする。**login で行は作らない**（3.3 節。初回の draw のとき `findOrInsertProgress` が既定値と同じ値で作る。読んだ）。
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
| C1 | login の Response | `HomeResponse` に `trx_gacha_list`・`daily_last_reset_at` を足す。既存のキーは変えない |
| C2 | 日次判定の共通部品 | `checkAndResetDaily` の判定を login でも使える形にする（書き込まない版）。draw と login で式が一致すること |
| C3 | 開催中のガチャの列挙 | 7 節（`queryOrMemory()` の全件に `is_active`・期間（イベント優先）の判定を掛ける。判定は draw の検証と部品を共通にする） |
| C4 | `TrxGacha` の `toResponseArray` | `daily_reset_at`・`total_reset_at` を応答に出さない（3.2 節） |
| C5 | テスト | login の `trx_gacha_list`（行あり・行なし・区切りの前後）、`daily_last_reset_at`（`DAY_START_TIME` の変更）、draw の 299（19001〜19004 など）・冪等 HIT・ロックの競合 |
| C7 | 日次・累計の回数の二重加算 | 現行は `GachaProgressService::updateProgress` が日次の回数に +1、累計の回数に `+ drawCount` をし、`DrawUseCase` の応答が `getDailyDrawCount() + 1` と `getTotalDrawCount() + drawCount` をさらに足す（読んだ。日次は DB の c+1 に対し応答は c+2。累計は 10 連で DB より 10 多い）。**日次の数え方は『引いた回数』（Q2 の決定）。10 連は 10 回**なので、`updateProgress` の日次も累計と同じく `+ drawCount`（10 連で +10）にする（現行の日次 +1 は直す）。加算を 1 か所（`updateProgress` の後の値）にし、応答（外側の `trx_gacha` と `daily_draw_count`・`total_draw_count`）は加算後の値をそのまま返す。日次の上限（19004）の判定も、この数え方（引いた回数）に合わせる。テストで DB と応答の一致（日次・累計の両方、1 回と 10 回の引き）を確かめる。**累計を含める追記は design-change（2026-12-24）で、この行が正**
| C8 | draw の応答の `trx_gacha` | 応答の外側に単数の `trx_gacha`（`mst_gacha_id`・`current_step`・`daily_draw_count`・`total_draw_count`・`is_delete`）を足す。`updated_resources` には出さない（Q5） |
| C6 | `GachaDrawException` の変換 | `GachaDrawException` を `GameException`（19007・19008 ほか。2.4 節）に変換する。現行は変換が無く、19006〜19010 は投げる箇所が無い（読んだ） |

draw の API の契約は変えない（コードの変更は無い。確定のみ）。

## 9. 未解決点・未確認

| # | 内容 | 扱い |
| --- | --- | --- |
| A1 | （解決）`trx_gacha` は `updated_resources` に出さず、応答の外側に `trx_gacha`（単数）を返す（2.5 節。Q5 の決定） | 決定済み |
| A2 | U2: `daily_last_reset_at` を返す。**次の区切りを求める方法は未決**（クライアントが `DAY_START_TIME` を持つか、サーバーが次の区切りを返すか）。端末時刻のずれへの対処（サーバー時刻を返す手段）も含む | S4 で決める。必要なら S2 を直す |
| A3 | draw の冪等・ロックの実挙動（5 節の未確認の項目）。**業務エラー（299）も保存される**（title-to-home の冪等の表の記述を根拠。読んだ。実測はしていない。未確認）。失敗後の再試行は新しい冪等キー、通信失敗の再送だけ同じキー | S3 のテストで確かめる |
| A4 | `ClockUtility::now()` の初期化の有無（6 節） | S3 で確かめる |
| A5 | 開催中のガチャの列挙（7 節。`queryOrMemory()` ＋ `EventPeriodResolver` で列挙できると**読んだ**。確定）。残りは性能と実挙動 | S3 で確かめる（縮小案は採らない） |
| A6 | `next_step_info.draw_count` の JSON の型、ループ・最終ステップでの `next_step_info` の挙動（2.3 節） | S3 のテストで確かめる |
| A7 | 19006〜19010 の出る箇所（パッケージ側）、`DIAMOND_NOT_ENOUGH`・`ITEM_NOT_ENOUGH` の数値 | S3 で確かめる。クライアントの文言（G-F9）は S4 |
| A8 | 累計（`total_draw_count`・`total_reset_at`）のリセットの有無（3.3 節） | S3 で確かめる。有るなら応答の扱いを足す |
| A9 | 確定枠の候補のマスター（現行名 `mst_gacha_step_bonus_content`。overview の旧名 `mst_gacha_step_guaranteed_candidate` は現行に無い）が配信の対象か（overview の U11）。db.md は「読んだ範囲では対象（未確認）」 | 配信の実行で確かめる（S3）。overview の表名の直しは人が決める |
| A11 | Q3（ステップごとの `cost_*` 列の扱い）は**人の回答待ち**。この文書では触らない | 人の回答後に決める |
| A10 | `daily_last_reset_at` のタイムゾーンのオフセットの実際の値（4 節） | S3 のテストで確かめる |
