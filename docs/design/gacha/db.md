# ガチャ DB 設計（S1 の次。サーバー側）

機能 `gacha` のサーバー側 DB 設計。対象は**既存のガチャのテーブルの棚卸し**（現行のマイグレーションを根拠に列・索引を確定する）と、ログインの応答に `trx_gacha_list` を足すために要る DB 上の扱い（既定値・読み方）。**新しいテーブルは作らない**（4・7 節で理由を書く）。

- 全体設計: `Nexus/docs/design/gacha/overview.md`（Nexus リポジトリ。マージ済み）
- 要件: `Nexus/docs/requirements/gacha.md`
- DB 全般の規約: `.claude/database.md`、命名: `.claude/naming-conventions.md`
- 同じ書き方の例: [title-to-home の db.md](../title-to-home/db.md)、[home-player-info の db.md](../home-player-info/db.md)
- 確かめ方の凡例: 「読んだ」= マイグレーション・モデル・コードを読んだだけ。「未確認」= 読んでも確かめられていない。**この文書の作成では、コマンドの実行（マイグレーション・テスト・SQL）は一切していない**。「実行」と書いた確認は無い。

## 1. 結論

| 項目 | 内容 |
| --- | --- |
| 新設するテーブル | なし。現行のテーブルで足りる |
| マスター（接続 `master`） | `mst_gacha`・`mst_gacha__l10n`・`mst_gacha_cost`・`mst_gacha_rarity_rate`・`mst_gacha_prize`・`mst_gacha_step`・`mst_gacha_step_bonus`・`mst_gacha_step_bonus_content`（8 表。2 節） |
| プレイヤーの状態（接続 `shardN`） | `trx_gacha`（複合主キー `sys_player_id, mst_gacha_id`。3.1） |
| ログ（接続 `shardN`） | `log_action_gacha_draw`（履歴。3.2）、`log_change_trx_gacha`（変更履歴の表。書き手は未確認。3.3） |
| overview の「確定枠」の表名 | overview の `mst_gacha_step_guaranteed`・`mst_gacha_step_guaranteed_candidate` は、**現行のマイグレーションにもモデルにも存在しない**（読んだ）。現行で同じ役割を持つのは `mst_gacha_step_bonus`（確定枠の設定）と `mst_gacha_step_bonus_content`（候補。`selection_type = choice` のときの選択肢）。この文書は現行の名前で書く（5 節の U11・6 節） |
| U10 | **確定（読んだ）**: `trx_gacha` の行が無いプレイヤーの現行の既定値は `current_step=1`・`daily_draw_count=0`・`total_draw_count=0`。行は初めて引くときに作る（3.1）。ログインの応答では、開催中のガチャについて行が無ければ**サーバーが既定値で埋めて返す**（api.md 7 節。確定）。DB への書き込みは増えない（5 節） |
| U11 | **読んだ範囲では対象（未確認）**: 候補のテーブルは配信の対象に入ると読める。配信の対象は `mst_%` に一致する全テーブル（5 節）。配信の実行では確かめていない。overview の表名は現行に無いので、名前の直しが要る（人の判断。5 節） |
| マイグレーション | 既存ファイルを直接書き換えてよい期間（`.claude/database.md` 3 節）。`trx_gacha_list` のための追加は無い。**`mst_gacha_step` の消費の 3 列（`cost_type`・`cost_mst_id`・`cost_amount`）を外す変更は S3 の作業**（2.7 節。4.2 節） |

## 2. マスターデータのテーブル（接続 `master`）

根拠: `packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php`（読んだ）。モデルは `api/app/Models/Master/MstGacha*.php`、Repository は `api/app/Repositories/Master/MstGacha*Repository.php`。全表に `deploy_key`（bigInteger、既定 2026010101、`index`）・`created_at`・`updated_at`（規約どおりの `dateTime`、既定 `CURRENT_TIMESTAMP`。`updated_at` は `ON UPDATE CURRENT_TIMESTAMP`）がある。以降の表では、この 3 列を省く。外部キー制約は張らない（規約）。

### 2.1 一覧

| テーブル | 役割 | 主キー | 主な参照 |
| --- | --- | --- | --- |
| `mst_gacha` | ガチャ本体（期間・日次上限・ステップ式か） | `id`（string） | なし |
| `mst_gacha__l10n` | タイトル・説明（言語別） | `(mst_gacha_id, language)`（`pk_gacha_language`） | `mst_gacha_id` |
| `mst_gacha_cost` | 回数（1 連・10 連）ごとの消費 | `id` | `mst_gacha_id` |
| `mst_gacha_rarity_rate` | レアリティごとの排出率（1/10000 単位） | `id` | `mst_gacha_id` |
| `mst_gacha_prize` | 景品（レアリティ・重み・ピックアップ） | `id` | `mst_gacha_id` |
| `mst_gacha_step` | ステップ式の各ステップ | `id` | `mst_gacha_id` |
| `mst_gacha_step_bonus` | ステップごとの確定枠（現行名。overview の `step_guaranteed` に相当） | `id` | `mst_gacha_step_id` |
| `mst_gacha_step_bonus_content` | 確定枠の中身・選択肢（現行名。overview の `step_guaranteed_candidate` に相当） | `id` | `mst_gacha_step_bonus_id` |

### 2.2 `mst_gacha`

| 列 | 型 | null | 既定 | 索引・備考 |
| --- | --- | --- | --- | --- |
| `deploy_key` | bigint | 不可 | 2026010101 | `index` |
| `id` | string(255) | 不可 | なし | **主キー**（ガチャ ID） |
| `sort_desc` | unsigned int | 不可 | 0 | 表示順（降順） |
| `is_active` | boolean | 不可 | true | `index`。有効フラグ |
| `start_at` | dateTime | 可 | NULL | 開始日時（NULL = 常時）。`(start_at, end_at)` の複合 `index` |
| `end_at` | dateTime | 可 | NULL | 終了日時（NULL = 無期限） |
| `daily_limit` | unsigned int | 不可 | 0 | 1 日の実行回数制限（0 = 無制限） |
| `has_step_up` | boolean | 不可 | false | ステップ式か |

### 2.3 `mst_gacha__l10n`

| 列 | 型 | null | 既定 | 備考 |
| --- | --- | --- | --- | --- |
| `deploy_key` | bigint | 不可 | 2026010101 | `index` |
| `mst_gacha_id` | string(255) | 不可 | なし | 主キーの一部（`mst_gacha.id`） |
| `language` | enum（ja, en, zh-TW, zh-CN, hi, es, fr, ar, id, pt, bn, ru, de, ko） | 不可 | なし | 主キーの一部 |
| `title` | string(255) | 不可 | なし | タイトル |
| `description` | text | 可 | NULL | 説明 |

### 2.4 `mst_gacha_cost`

| 列 | 型 | null | 既定 | 索引・備考 |
| --- | --- | --- | --- | --- |
| `id` | string(255) | 不可 | なし | **主キー** |
| `mst_gacha_id` | string(255) | 不可 | なし | `index` |
| `draw_count` | unsigned int | 不可 | なし | 実行回数（1・10 など） |
| `cost_type` | enum（diamond, paid_diamond, item） | 不可 | なし | |
| `cost_mst_id` | string(255) | 可 | NULL | `cost_type = item` のときの `mst_item_id` |
| `cost_amount` | unsigned int | 不可 | なし | |
| `is_active` | boolean | 不可 | true | `index` |

一意: `uk_gacha_cost`（`mst_gacha_id, draw_count, cost_type, cost_mst_id`）。`cost_mst_id` は NULL を許すので、MySQL の一意制約では NULL を含む行は重複扱いにならない（`diamond` で同じ `draw_count` の行が 2 本入りうる。入るかは運営のシートの検証次第で、**未確認**）。

### 2.5 `mst_gacha_rarity_rate`

| 列 | 型 | null | 既定 | 索引・備考 |
| --- | --- | --- | --- | --- |
| `id` | string(255) | 不可 | なし | **主キー** |
| `mst_gacha_id` | string(255) | 不可 | なし | 一意 `uk_gacha_rarity`（`mst_gacha_id, rarity`） |
| `rarity` | unsigned tinyint | 不可 | なし | 1〜5（5 が最高） |
| `rate` | unsigned int | 不可 | なし | 排出率（10000 分率。500 = 5%）。**クライアントの排出率の表示は、この列をそのまま読む**（overview 2 節） |

### 2.6 `mst_gacha_prize`

| 列 | 型 | null | 既定 | 索引・備考 |
| --- | --- | --- | --- | --- |
| `id` | string(255) | 不可 | なし | **主キー** |
| `mst_gacha_id` | string(255) | 不可 | なし | `(mst_gacha_id, rarity)` の複合 `index` |
| `rarity` | unsigned tinyint | 不可 | なし | 1〜5 |
| `content_type` | enum（item, unit, equipment） | 不可 | なし | |
| `content_mst_id` | string(255) | 不可 | なし | |
| `content_option` | json | 可 | NULL | 例 `{"grade":1,"level":5}` |
| `content_quantity` | unsigned int | 不可 | 1 | 1 配布あたりの数量 |
| `amount` | unsigned int | 不可 | 1 | 配布回数（`content_quantity × amount` が実配布量） |
| `weight` | unsigned int | 不可 | 1 | 同レアリティ内の重み |
| `is_pickup` | boolean | 不可 | false | `index` |
| `is_active` | boolean | 不可 | true | `index` |

### 2.7 `mst_gacha_step`

| 列 | 型 | null | 既定 | 索引・備考 |
| --- | --- | --- | --- | --- |
| `id` | string(255) | 不可 | なし | **主キー** |
| `mst_gacha_id` | string(255) | 不可 | なし | `index`。一意 `uk_gacha_step`（`mst_gacha_id, step_number`） |
| `step_number` | unsigned int | 不可 | なし | 1, 2, 3... |
| `draw_count` | unsigned int | 不可 | 10 | |
| `is_loop_start` | boolean | 不可 | false | ループ開始ステップか |
| `is_active` | boolean | 不可 | true | |

**消費の列（`cost_type`・`cost_mst_id`・`cost_amount`）は外す（人の決定。Q3）**。理由: 現行の draw は `mst_gacha_step` の消費の列を読まない（`DrawUseCase` は `mst_gacha_cost` を先に確定して `GachaCostService` に渡す。読んだ）。外す決定をした。消費は `mst_gacha_cost`（2.4 節）だけで決める。マイグレーション（`2026_01_01_000001_create_gacha_tables.php`）の変更は **S3 の作業**（既存のマイグレーションファイルを書き換える。共有の検証環境が無い間は可。4.2 節）。運営ツールの取り込みの列も合わせて直す（S3・運営ツール側）。

### 2.8 `mst_gacha_step_bonus`（確定枠の設定）

| 列 | 型 | null | 既定 | 索引・備考 |
| --- | --- | --- | --- | --- |
| `id` | string(255) | 不可 | なし | **主キー** |
| `mst_gacha_step_id` | string(255) | 不可 | なし | `index`。一意 `uk_step_bonus`（`mst_gacha_step_id, position`） |
| `position` | unsigned int | 不可 | なし | ボーナス位置（0 = ランダム位置） |
| `bonus_count` | unsigned int | 不可 | 1 | |
| `selection_type` | enum（none, random, choice） | 不可 | none | `choice` = 利用者が候補から選ぶ（G-F6） |
| `bonus_rarity` | unsigned tinyint | 可 | NULL | NULL = 指定なし |
| `bonus_content_type` | enum（item, unit, equipment） | 可 | NULL | NULL = 任意 |
| `is_pickup_only` | boolean | 不可 | false | |
| `is_active` | boolean | 不可 | true | |

### 2.9 `mst_gacha_step_bonus_content`（確定枠の候補）

| 列 | 型 | null | 既定 | 索引・備考 |
| --- | --- | --- | --- | --- |
| `id` | string(255) | 不可 | なし | **主キー**。`choice` のとき、クライアントが選んで送る候補 ID はこの `id`（読んだ。`ChoiceDrawStrategy` が `selectContentById` で引き、`getStepBonusId()` が親の `id` と一致するかを検証する） |
| `mst_gacha_step_bonus_id` | string(255) | 不可 | なし | `index`（`idx_step_bonus_id`） |
| `content_type` | enum（item, unit, equipment） | 不可 | なし | |
| `content_mst_id` | string(255) | 不可 | なし | |
| `content_option` | json | 可 | NULL | |
| `content_quantity` | unsigned int | 不可 | 1 | |
| `amount` | unsigned int | 不可 | 1 | |
| `weight` | unsigned int | 不可 | 1 | `random` のときの抽選の重み |
| `sort_order` | unsigned int | 不可 | 0 | `choice` のときの表示順 |
| `is_active` | boolean | 不可 | true | |

### 2.10 版の切り替え（`start_at`・`deploy_key`）との関係（overview 4.1）

- マスターの現在版は、system の `sys_deploy`（`deploy_key`・`start_at`・`is_active`）で切り替わる。**最新は `start_at` が最も新しい（現在以前の）行**。API は版ごとの master DB（`-master-{deploy_key}-{HASH16}`）へ `master` 接続を切り替えて読む（読んだ。`.claude/database.md` 7 節）。
- この `start_at` は `sys_deploy` の列で、**`mst_gacha.start_at`・`end_at`（ガチャの開催期間）とは別物**。前者は「どの版が現在か」、後者は「その版の中のどのガチャが開催中か」。開催の前のガチャの行を、現在配られている版には入れず、開催ごとの予約版（マスター全量）にだけ入れる（overview 4.1。運営ツール側の運用。U3 は本書の範囲外）。
- **ガチャの開催期間の判定は二重になる**: 版の切り替え（開催前は行が配られない）と `mst_gacha.start_at`・`end_at`（行が配られていても期間外なら引けない。G-F1）。サーバーの検証は `mst_gacha.start_at`・`end_at` を見る（読んだ。判定の詳細は S2）。
- `deploy_key` の既定値 2026010101 はマイグレーションの既定で、実際の行は運営ツールの build が版ごとの値で入れる（読んだ。`.claude/database.md` 7 節）。この設計では列を足さない。
- 版の DB は作成後に書き換えない（読んだ）。開催の変更（期間の延長など）は、新しい版を作る。
- 予約帯（`deploy_key >= 7000000000`）の版は本番では配らない（読んだ。`.claude/database.md` 7 節）。排出率を開催前にクライアントへ載せない条件はここに依る。

## 3. プレイヤーの状態とログ（接続 `shardN`）

プレイヤー単位のテーブル（`trx_*` と `log_*`）は、プレイヤーごとに決まったシャード（`shard1`..`shardN`）に入る。`_BaseTrx`・`_BaseLog` の `$connection = null` で、ログイン中プレイヤーのシャードを自動で解決する（読んだ。`.claude/database.md` 1・2 節）。trx と log は同じシャード DB に入り、マイグレーションは `shard/` の 1 系統（接続名は書かない）。

### 3.1 `trx_gacha`（プレイヤー × ガチャの進行）

根拠: `packages/nexus-gacha/database/migrations/shard/2026_01_01_000001_create_gacha_tables.php`、`api/app/Models/Shard/TrxGacha.php`、`api/app/Repositories/Shard/TrxGachaRepository.php`（読んだ）。

| 列 | 型 | null | 既定 | 索引・備考 |
| --- | --- | --- | --- | --- |
| `sys_player_id` | unsigned bigint | 不可 | なし | 主キーの一部。`index`（単独。主キーの先頭列と重複しているので、冗長な索引。5.1 の指摘 1） |
| `mst_gacha_id` | string(255) | 不可 | なし | 主キーの一部 |
| `current_step` | unsigned int | 不可 | 1 | ステップ式の現在のステップ番号 |
| `daily_draw_count` | unsigned int | 不可 | 0 | 本日の実行回数 |
| `daily_reset_at` | dateTime | 可 | NULL | 日次カウントを最後にリセットした日時 |
| `total_draw_count` | unsigned int | 不可 | 0 | 累計の実行回数 |
| `total_reset_at` | dateTime | 可 | NULL | 累計カウントを最後にリセットした日時 |
| `is_delete` | boolean | 不可 | false | 論理削除 |
| `created_at`・`updated_at` | dateTime | 不可 | 規約どおり | |

- 主キー `pk_gacha`（`sys_player_id, mst_gacha_id`）。**`id` 列を持たない**（trx の複合主キーは `id` 不要。規約。TiDB の UUID 変換の対象は単一の `id` 主キーの表だけなので、この表は変換されない。読んだ）。
- 参照: `mst_gacha_id` は `mst_gacha.id`（制約なし）。
- **行の作り方（読んだ。`GachaProgressService::findOrInsertProgress`）**: 初めて引くときに、`current_step = 1`・`daily_draw_count = 0`・`total_draw_count = 0`・`daily_reset_at` と `total_reset_at` を引いた時刻にして INSERT する。ログインでは行を作らない（ログインが書くのは、区切りを過ぎた既存の行の更新だけ。次の項）。
- **日次のリセット（読んだ。`checkAndResetDaily`）**: `daily_reset_at` が NULL か、いまのゲーム内日付の開始（`ClockUtility::calcGameDayStart()`。`DAY_START_TIME`。既定 UTC 0 時）より前なら、`daily_draw_count` を 0 にして `daily_reset_at` を更新する（サーバー PR #228 でマージ済み。overview 1 節）。**ログインも同じ判定で、その日の最初の login のとき、区切りを過ぎた既存の行の `daily_reset_at` を今日の区切りに、`daily_draw_count` を 0 に更新する**（人の決定。api.md 3.3・C10）。この表の書き手は draw と login（どちらも shard）。更新後は draw の `checkAndResetDaily` は何もしない。
- **カウントの数え方（読んだ。`updateProgress`）**: `daily_draw_count` は引くたびに **+1**（10 連でも +1）、`total_draw_count` は `drawCount` 分を足す。`mst_gacha.daily_limit` の「実行回数」は、現行では**操作の回数**（10 連 1 回 = 1）と読める。要件 G-F4 の数え方と合っているかは、api.md（S2）で確かめる（本書では確定しない）。
- 読み出し: `selectMapBySysPlayerId` でプレイヤーの全行を取り、`mst_gacha_id` で絞る（読んだ）。**ログインの `trx_gacha_list` は、この「プレイヤーの全行」をそのまま使える**ので、新しい索引・読み出しは要らない。

### 3.2 `log_action_gacha_draw`（引いた履歴）

根拠: `api/database/migrations/shard/2026_01_01_000001_create_game_log_tables.php`（パッケージに属さない `log_action_*` は `api/` に置く規約。読んだ）、`api/app/Models/Shard/LogGachaDraw.php`、`DrawUseCase::persistHistory`（読んだ）。

| 列 | 型 | null | 既定 | 索引・備考 |
| --- | --- | --- | --- | --- |
| `id` | bigint unsigned 自動採番 | 不可 | | **主キー**（TiDB モードでは UUID に変わる） |
| `unique_request_id` | string(255) | 不可 | なし | **一意**（`X-Unique-Request-Identifier`。無ければ UUID を振る） |
| `sys_player_id` | unsigned bigint | 不可 | なし | `index` |
| `mst_gacha_id` | string(255) | 不可 | なし | `index` |
| `draw_count` | unsigned int | 不可 | なし | 実行回数（1 か 10） |
| `cost_type` | string(255) | 不可 | なし | 使った消費の種別 |
| `cost_mst_id` | string(255) | 可 | NULL | |
| `cost_amount` | unsigned int | 不可 | なし | |
| `result` | json | 可 | NULL | 景品一覧（呼び出し側が JSON にして渡す） |
| `system_at` | dateTime | 不可 | なし | アプリの時刻。`index` |
| `created_at`・`updated_at` | dateTime | 不可 | 規約どおり | |

- **追記専用**（更新・削除しない）。**クライアントは読まない**（要件 Q6。履歴の画面は作らない）。
- `unique_request_id` が一意なので、**同じ冪等キーでの再送が、履歴の 2 行目を INSERT すると一意制約違反になる**。これが「同じキーの再送に保存した結果を返す」（G-F8）を満たす手段になるかは、冪等のミドルウェアの範囲（overview U7）と合わせて S2 で確かめる。**本書では確定しない（未確認）**。
- `result` の景品の項目名は、モデルのコメントとテスト（`api/tests/Feature/Gacha/GachaDrawTest.php`）に合わせる。形は本書では決めない（S2）。

### 3.3 `log_change_trx_gacha`（`trx_gacha` の変更履歴）

根拠: `packages/nexus-gacha/database/migrations/shard/2026_01_01_000001_create_gacha_log_tables.php`（読んだ）。列は `id`（自動採番）・`sys_player_id`・`mst_gacha_id`（可）・`operation_type`（enum: insert, update, delete）・`before_data`・`after_data`・`changed_columns`（json、可）・`current_step`・`daily_draw_count`・`total_draw_count`（可）・`reason`（string(100)、可）・`metadata`（json、可）・`unique_request_id`（string(100)、可）・`api_endpoint`（string(255)、可）・`admin_id`（可）・`created_at`。索引は `sys_player_id`・`mst_gacha_id`・`operation_type`・`reason`・`created_at`。

- **書き込む側（Model・Repository・UseCase）は、`api/app`・`packages/*/src` を `log_change_trx_gacha`・`LogChangeTrx` で検索して見つからなかった**（読んだ。grep の範囲に限る）。つまり**表はあるが、現行では書かれていない**可能性が高い。確定には、PITR のロガー（`packages/nexus-core/src/Pitr`）が表名を動的に組み立てて書いていないかを読む必要があり、**未確認**。
- 規約違反の可能性: `operation_type` が enum（system/trx/log では enum を使わない。`.claude/database.md` 5 節）、`unique_request_id` が string(100)（`log_action_gacha_draw` は 255）、列の既定・命名が `log_change_trx`（全テーブル共通の表）と別形式。**書かれていないなら、この表は削除候補**だが、本書では決めない（5.1 の指摘 2）。

## 4. シャード方針とマイグレーション方針

### 4.1 シャード方針（決定）

- プレイヤー単位のデータ（`trx_gacha`・`log_action_gacha_draw`・`log_change_trx_gacha`）は shard に入れる。プレイヤー作成時に一度だけ割り当てたシャードが使われる（読んだ。`.claude/database.md` 2 節）。
- **`trx_gacha_history` に相当する表は作らない**。履歴は `log_action_gacha_draw`（`log_*` は `shardN` と同じ DB）が受け持つ。log 専用の DB・接続は無い（読んだ）。
- `log_action_gacha_draw` は他プレイヤーから参照されず、シャードをまたぐ検索もしない。system には置かない。
- `trx_gacha` はプレイヤー本人だけが読み書きする。書き手は draw と login（どちらも shard）。ログインの `trx_gacha_list` は、ログイン中プレイヤーのシャードの `trx_gacha` の全行を読み、区切りを過ぎた既存の行だけを同じトランザクションで更新する。シャードをまたがない（同じシャードで完結する）。
- ガチャのマスターの 8 表は master 接続（読み取り専用）。シャードに置かない。

### 4.2 マイグレーション方針

- 既存のマイグレーションは、**共有の検証環境を作るまでは直接書き換えてよい**（`.claude/database.md` 3 節。凍結後は新しいファイルで足す。凍結済みかどうかは本書の作成時点の `database.md` の記載に従う。凍結の記載は無い。読んだ）。
- ファイルの置き場: master は `packages/nexus-gacha/database/migrations/master/2026_01_01_000001_create_gacha_tables.php`、shard の `trx_gacha` は `.../shard/2026_01_01_000001_create_gacha_tables.php`、ログは `.../shard/2026_01_01_000001_create_gacha_log_tables.php`（`log_change_trx_gacha`）と、`api/database/migrations/shard/2026_01_01_000001_create_game_log_tables.php`（`log_action_gacha_draw`）。
- **`mst_gacha_step` の消費の 3 列を外す**（2.7 節。Q3。S3 の作業。既存ファイルの書き換え）。
- **この機能（ログインの `trx_gacha_list` の追加）で、列・表の追加は不要**。`trx_gacha` の全列がすでにログインの応答に足りる（`current_step`・`daily_draw_count`・`daily_reset_at` など）。
- 直すか決めるもの（5.1 に挙げた指摘。本書では直さず、S2・実装の時点で決める）: 1. `trx_gacha.index('sys_player_id')` の冗長な索引の削除、2. `log_change_trx_gacha` の要否、3. 整数列を BigInt にそろえる（ADR 0006。「既存列の移行は別作業」）。
- 直すときは、既存ファイルの書き換え → `make migrate-fresh` → `make seed` で作り直す。**版ごとの master DB は `make migrate-fresh` で作り直されない**ので、mst のマイグレーションを書き換えたときは、基底 DB を作り直したうえで tool の `master:build` などで版の DB を作り直す（`.claude/database.md` 3 節）。

## 5. 未解決点の扱い

### U10: `trx_gacha` が無いプレイヤーの既定値（確定）

- 確かめ方: **読んだ**（`GachaProgressService::findOrInsertProgress`、マイグレーションの既定値）。
- 現行の既定値は、`current_step = 1`・`daily_draw_count = 0`・`total_draw_count = 0`・`daily_reset_at`・`total_reset_at` は引いた時刻。**行は初めて引くときに作られる**（ログインでは行を作らない。区切りを過ぎた既存の行だけ更新する）。マイグレーションの列の既定も `current_step = 1`・各カウント 0。
- ログインの応答では、**行が無い開催中のガチャは、サーバーが既定値で埋めて返す**（api.md 7 節で確定。開催中の列挙は `MstGachaRepository` の全件と `EventPeriodResolver` で行える。読んだ）。DB の面では新しい列・行は要らない。**ログイン時に空行を INSERT しない**（書き込みを増やさず、既存の「引くときに作る」を変えない）。
- 注意: 行があっても、`daily_reset_at` が区切りより前なら、保存された `daily_draw_count` は「古い日の値」である。ログインは、**その日の最初の login のとき、この行の `daily_reset_at` を今日の区切りに、`daily_draw_count` を 0 に更新して**から返す（人の決定。api.md 3.3。前の決定『書き戻さない・読み替えだけ』は取り消し）。判定は引くときのリセット（`checkAndResetDaily`）と同じ。

### U11: 確定枠の候補テーブルが配信対象か（読んだ範囲では対象（未確認）。表名に食い違いあり）

- 確かめ方: **読んだ**（`tool/app/Services/MasterDataExporter.php` の `listTableNames()`。配信 SQLite の書き出しは、版の DB の `SHOW TABLES LIKE 'mst_%'` で全テーブルを列挙する。`__l10n` は親と同じグループに入る）。
- 配信の対象は、**`mst_` で始まる全テーブル**。個別の除外の一覧は、読んだ範囲では見つからなかった。ガチャの 8 表（`mst_gacha_step_bonus_content` を含む）は**すべて配信の対象**。
- **食い違い**: overview（7 節 U11 と 2 節）の `mst_gacha_step_guaranteed_candidate` は、現行のマイグレーション・モデル・Repository のどこにもない（読んだ。`packages/nexus-gacha` と `api/` の検索）。出てくるのは古い設計メモ `docs/api/features/gacha_implementation.md`（名前が古いと注記済み）だけ。現行で同じ役割は `mst_gacha_step_bonus_content`（候補）と `mst_gacha_step_bonus`（確定枠）。**overview の表名は、現行の名前に直す**（設計の側の直しの扱いは、人が決める。本書の範囲外）。
- 読んだのはコードだけで、実際に配信の SQLite に入るかを動かして確かめてはいない（**未確認**）。

### 5.1 現行の DB への指摘（直すかは未決）

| # | 指摘 | 扱い |
| --- | --- | --- |
| 1 | `trx_gacha.index('sys_player_id')` は、主キー `(sys_player_id, mst_gacha_id)` の先頭列と重複する（規約「重複インデックスを重ねない」に反する） | 次にこのファイルを書き換えるとき（S3 の実装）に外す案。要否は人が決める。既存ファイルの書き換えは可（4.2） |
| 2 | `log_change_trx_gacha` に書き手が見つからない（3.3）。enum の使用など、規約と合わない点もある | 書き手を確かめてから、削除か直しかを決める（未確認） |
| 3 | `mst_gacha_cost.uk_gacha_cost` は `cost_mst_id` が NULL のとき、重複を防げない（2.4） | 運営ツールの取り込みの検証で防ぐ（検証の有無は未確認）。S2・運営ツール側で確認 |
| 4 | 整数列が `unsignedInteger`・`unsignedTinyInteger`（規約は boolean 以外 BigInt。ADR 0006。「既存列の移行は別作業」） | 本機能では触らない。別作業 |

## 6. ER 図

overview の表名ではなく、**現行の表名**で描く。外部キー制約は張らない（図の線は論理的な参照）。

```mermaid
erDiagram
    mst_gacha ||--o{ mst_gacha__l10n : "mst_gacha_id"
    mst_gacha ||--o{ mst_gacha_cost : "mst_gacha_id"
    mst_gacha ||--o{ mst_gacha_rarity_rate : "mst_gacha_id"
    mst_gacha ||--o{ mst_gacha_prize : "mst_gacha_id"
    mst_gacha ||--o{ mst_gacha_step : "mst_gacha_id"
    mst_gacha_step ||--o{ mst_gacha_step_bonus : "mst_gacha_step_id"
    mst_gacha_step_bonus ||--o{ mst_gacha_step_bonus_content : "mst_gacha_step_bonus_id"
    mst_gacha ||--o{ trx_gacha : "mst_gacha_id"
    sys_player ||--o{ trx_gacha : "sys_player_id"
    mst_gacha ||--o{ log_action_gacha_draw : "mst_gacha_id"
    sys_player ||--o{ log_action_gacha_draw : "sys_player_id"
    mst_gacha ||--o{ log_change_trx_gacha : "mst_gacha_id"

    mst_gacha {
        string id PK
        bigint deploy_key
        boolean is_active
        dateTime start_at
        dateTime end_at
        int daily_limit
        boolean has_step_up
    }
    mst_gacha_step {
        string id PK
        string mst_gacha_id
        int step_number
        boolean is_loop_start
    }
    mst_gacha_step_bonus {
        string id PK
        string mst_gacha_step_id
        int position
        string selection_type
    }
    mst_gacha_step_bonus_content {
        string id PK
        string mst_gacha_step_bonus_id
        string content_type
        string content_mst_id
    }
    trx_gacha {
        bigint sys_player_id PK
        string mst_gacha_id PK
        int current_step
        int daily_draw_count
        dateTime daily_reset_at
        int total_draw_count
        dateTime total_reset_at
        boolean is_delete
    }
    log_action_gacha_draw {
        bigint id PK
        string unique_request_id UK
        bigint sys_player_id
        string mst_gacha_id
        int draw_count
        json result
    }
```

`mst_gacha_cost`・`mst_gacha_rarity_rate`・`mst_gacha_prize`・`mst_gacha__l10n` の列は 2 節。`sys_player`（system 接続）は参照元の表として描いただけで、列は本機能で変えない。ただし `sys_player.last_login_at`（login のときに更新される既存の列）は、draw の日跨ぎの判定（`calcGameDayStart()` との比較。1700。api.md 4 節）に読む。列は既存で、新設しない。

## 7. 決めたこと・仮置き

| # | 内容 | 状態 |
| --- | --- | --- |
| D1 | 新しいテーブル・列は作らない。ログインの `trx_gacha_list` は `trx_gacha` の既存の列から作り、`daily_last_reset_at` は `daily_reset_at` の値をそのまま返す（行が無いときだけ `calcGameDayStart()`） | 決定案（本書。S2 で api.md と整合させる） |
| D2 | `trx_gacha_history` 相当の表は作らず、履歴は `log_action_gacha_draw` | 決定案 |
| D3 | ログインで `trx_gacha` の空行を INSERT しない。区切りを過ぎた既存の行は、その日の最初の login で `daily_reset_at`（今日の区切り）・`daily_draw_count`（0）を更新する（同じトランザクション。shard。前の決定『書き戻さない』は取り消し）。行が無い開催中のガチャは、サーバーが既定値で返す（api.md 3.2・7 節） | api.md で確定（読んだ範囲。実装・テストは S3） |
| D4 | overview の「確定枠」の表名（`step_guaranteed`・`step_guaranteed_candidate`）は、現行の `step_bonus`・`step_bonus_content` の名前で扱う | 仮置き。overview の直しは人が決める |
| D5 | 5.1 の 1〜4 の直しは、本機能では実施しない（S3 で再確認） | 仮置き |
| D6 | `daily_draw_count` を操作の回数（10 連 = 1）として扱う現行を、そのまま使う | 仮置き（G-F4 との照合は未了。10 連を 1 回と数えるか 10 回と数えるかは人の決定。PR 本文に上げる） |
| D7 | `mst_gacha_step` の `cost_type`・`cost_mst_id`・`cost_amount` を外す。消費は `mst_gacha_cost` だけで決める（2.7 節） | 決定（人の決定。Q3）。マイグレーションの変更は S3 |
