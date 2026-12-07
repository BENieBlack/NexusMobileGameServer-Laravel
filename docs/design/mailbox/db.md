# メールボックス DB 設計（S2）

機能 `mailbox` のサーバー側 DB 設計。既に実装済みの機能なので、**実装（マイグレーション・Model・Repository）が正**で、ここにはコードを読んで、または実行して確かめた事実と、今回の変更（C1〜C5）に伴う DB の扱いを書く。確かめていないものは「未確認」と書く。

- 要件: `Nexus/docs/requirements/mailbox.md`（**仕様の正本**。F / Q の節記号で指す）、全体設計: `Nexus/docs/design/mailbox/overview.md`（マージ済み。C1〜C6・D1〜D4・N1〜N10 はそこの記号）
- API: [api.md](api.md)、シーケンス: [sequence.md](sequence.md)
- DB 全般の規約: `.claude/database.md`
- 凡例: 「読んだ」= コードを読んだだけ。「実行」= テスト用 DB に対する一時的な Feature テストで確かめた（テストは確認後に削除済みで、リポジトリには残していない）。サーバーは main `6e16e3f5` 時点。

## 1. 結論

| 項目 | 内容 |
| --- | --- |
| **スキーマ変更** | **なし**。C1〜C5 は UseCase・Response・（C3 のための）配送の共通処理の変更で、列・索引・テーブルは増減しない。新しいエラーコード（MAILBOX_EXPIRED）は PHP の定数で、DB に表を持たない。テーブルの追加・マイグレーションの追加は無い（2 節） |
| 関係するテーブル | trx: `trx_mailbox`（シャード）／ mst: `mst_mailbox`・`mst_mailbox_content`・`mst_message`・`mst_message__l10n`（1 節の表） |
| シャード方針 | `trx_mailbox` はプレイヤーのシャード（`sys_player_id` で決まる。接続は `ApiSession` が解決）。mst は 1 つの DB（版ごとに切り替わる。`master.version` ミドルウェア）。シャードをまたぐ処理は API には無い。バッチだけ全シャードを走査する（4 節） |
| マスターデータ | `mst_%` の全表が配信 SQLite の対象で、除外は無い。メールのマスターもクライアントへ配信される（読んだ。5 節）。クライアントは読まない方針（overview 2 節）。メールの本文はサーバーが展開して返す |
| mst の `id` | `mst_mailbox.id`・`mst_message.id`・`mst_mailbox_content.id` は string の主キーで、AUTO_INCREMENT は使っていない。`mst_message__l10n` は複合主キー `(mst_message_id, language)`。規約（`.claude/database.md`。mst に AUTO_INCREMENT を使わない）に合っている（読んだ。実 DB の `SHOW CREATE TABLE` でも確認。2 節） |
| ER 図 | 3 節 |
| 録画用シーダー（C6） | 6 節（テーブルの中身の設計。S3 で作る） |

### 規約との差（実装の事実。変更しない）

| 規約 | 実装 |
| --- | --- |
| sys / trx / log に ENUM を使わない | `trx_mailbox` に ENUM は無い。`log_change_trx_mailbox.operation_type` は ENUM（insert / update / delete）。mst の ENUM（`category`・`priority`・`sender_type`・`content_type`・`rarity`・`language`）は規約の対象外 |
| 外部キー制約を張らない | 張っていない（`mst_mailbox_id` などは文字列の参照のみ） |
| 日時は `dateTime`、`timestamps()` を使わない | 守っている（`created_at` / `updated_at` は `dateTime`） |
| mst の全テーブルに `deploy_key` | 全 4 テーブル（`mst_message`・`mst_message__l10n`・`mst_mailbox`・`mst_mailbox_content`）にある。`deploy_key` は既定値 2026010101 |
| trx の主キー | `trx_mailbox.id` は AUTO_INCREMENT（**シャード内でだけ一意**。別シャードに同じ値の行がありうる。所有者の検査があるので実害は無い。4 節） |

## 2. 現行のテーブル定義（実 DB の `SHOW CREATE TABLE` とマイグレーションで確認）

マイグレーション: `packages/nexus-mailbox/database/migrations/`（`master/2026_01_01_000001_create_mailbox_tables.php`・`shard/2026_01_01_000001_create_mailbox_tables.php`・`shard/2026_01_01_000001_create_mailbox_log_tables.php`）。Model: `api/app/Models/Shard/TrxMailbox.php`・`api/app/Models/Master/{MstMailbox,MstMailboxContent,MstMessage,MstMessageL10n}.php`。実 DB（開発 DB。読み取りのみ。DB の作り直しはしていない）の定義はマイグレーションと一致していた。

### 2.1 `trx_mailbox`（trx。プレイヤーのシャード）

| 列 | 型 | null | 既定 | 説明 |
| --- | --- | --- | --- | --- |
| id | bigint unsigned（AUTO_INCREMENT） | 不可 | - | 主キー。API の `trx_mailbox_id` |
| sys_player_id | bigint unsigned | 不可 | - | 宛先のプレイヤー（シャードキー。Model の `selectKeys`） |
| mst_mailbox_id | varchar(255) | 不可 | - | `mst_mailbox.id`（文字列の参照。外部キー無し） |
| is_opened | tinyint(1) | 不可 | 0 | 既読フラグ |
| is_received | tinyint(1) | 不可 | 0 | 受け取り済みフラグ |
| is_protected | tinyint(1) | 不可 | 0 | ロック（期限切れの自動削除から守る。API では `is_locked`／一覧では `is_protected`） |
| is_delete | tinyint(1) | 不可 | 0 | 論理削除（期限切れバッチが立てる。API からは立てない） |
| expires_at | datetime | **可** | NULL | 有効期限（NULL = 無期限） |
| read_at | datetime | 可 | NULL | 既読日時（初回の既読で記録） |
| received_at | datetime | 可 | NULL | 受け取り日時 |
| sender_name | varchar(255) | 可 | NULL | 送信者名（動的。書く処理は現行に無い） |
| custom_params | json | 可 | NULL | テンプレート置換用の値（`{player.name}` 等。書く処理は現行に無い） |
| created_at / updated_at | datetime | 不可 | 現在時刻 | `updated_at` は ON UPDATE |

索引: 主キー `id`、`(sys_player_id, is_delete)`、`(sys_player_id, is_opened, is_received)`、`(mst_mailbox_id)`、`idx_expires_at (sys_player_id, expires_at)`、`idx_protected (sys_player_id, is_protected, is_delete)`。

読み取りの使われ方（読んだ）: 一覧は `sys_player_id` ＋ `is_delete = 0` ＋ `expires_at`、未読数は `sys_player_id` ＋ `is_delete = 0` ＋ `read_at IS NULL` ＋ `expires_at`、単体は主キー。**`(sys_player_id, is_delete)` の索引で足りる**（1 人あたりのメール数が小さい前提。上限・ページングは無い。Q6）。バッチは `(is_delete, is_protected, expires_at)` で全プレイヤーを走査するが、この条件に使える索引は無い（先頭列が `sys_player_id` の複合のみ）。バッチは 1 日 1 回・上限 1,000 件で、今回の変更では触らないので、索引は足さない（性能は未確認。気になるときは別の機能で見る）。

### 2.2 `mst_message`・`mst_message__l10n`（mst）

| テーブル | 列 | 型 | null | 説明 |
| --- | --- | --- | --- | --- |
| mst_message | deploy_key | bigint | 不可 | 既定 2026010101 |
| | id（主キー） | varchar(255) | 不可 | メッセージ ID |
| | created_at / updated_at | datetime | 不可 | |
| mst_message__l10n | deploy_key | bigint | 不可 | |
| | mst_message_id | varchar(255) | 不可 | 主キーの 1 列目 |
| | language | enum(14 言語: ja, en, zh-TW, zh-CN, hi, es, fr, ar, id, pt, bn, ru, de, ko) | 不可 | 主キーの 2 列目 |
| | title | varchar(255) | 不可 | テンプレート（`{player.name}` 等のプレースホルダーを含みうる） |
| | body | text | 不可 | 同上 |
| | created_at / updated_at | datetime | 不可 | |

主キー: `mst_message(id)`、`mst_message__l10n(mst_message_id, language)`（`pk_message_language`）。索引: 両方に `deploy_key`。

### 2.3 `mst_mailbox`（mst）

| 列 | 型 | null | 既定 | 説明 |
| --- | --- | --- | --- | --- |
| deploy_key | bigint | 不可 | 2026010101 | |
| id（主キー） | varchar(255) | 不可 | - | 一覧の `mst_mailbox_id` |
| mst_message_id | varchar(255) | 不可 | - | 文言（`mst_message`）への参照 |
| category | enum(system, battle, alliance, friend, trade, reward, personal) | 不可 | system | |
| priority | enum(normal, important, urgent) | 不可 | normal | |
| sender_type | enum(system, player, alliance, npc) | 不可 | system | |
| sender_id | varchar(255) | 可 | NULL | 多相参照（未使用。現状どこからも書かれない） |
| expires_in_days | int unsigned | 不可 | 30 | 0 = 無期限。**`trx_mailbox.expires_at` へ写す処理は現行に無い**（メールを作る処理が無いため。対象外） |
| icon_url | varchar(512) | 可 | NULL | |
| is_bulk_distributable | tinyint(1) | 不可 | 0 | 一斉配信フラグ（対象外。受け取り側は読まない） |
| created_at / updated_at | datetime | 不可 | 現在時刻 | |

索引: 主キー `id`、`deploy_key`、`mst_message_id`、`category`、`(category, priority)`。

### 2.4 `mst_mailbox_content`（mst）

| 列 | 型 | null | 既定 | 説明 |
| --- | --- | --- | --- | --- |
| id（主キー） | varchar(255) | 不可 | - | `{mst_mailbox_id}:{content_type}:{content_mst_id}`（`MstMailboxContent::makeId`）。AUTO_INCREMENT ではない |
| deploy_key | bigint | 不可 | 2026010101 | |
| mst_mailbox_id | varchar(255) | 不可 | - | 親 |
| content_type | enum(paid_diamond, item, unit, equipment, gold, food, wood, stone, stamina, experience, alliance_points, custom) | 不可 | - | **12 種**（食い違い D5。5 節） |
| content_mst_id | varchar(255) | 不可 | - | 付与するもの（アイテム・ユニット等）の ID |
| content_option | json | 可 | NULL | 例 `{"grade":1,"level":5}`（**付与処理は読んでいない**。読んだ） |
| content_quantity | int unsigned | 不可 | 1 | 1 回あたりの数量 |
| amount | int unsigned | 不可 | 1 | 回数。**付与量 = content_quantity × amount** |
| rarity | enum(C, UC, R, SR, SSR, UR) | 可 | NULL | 表示用 |
| is_highlight | tinyint(1) | 不可 | 0 | 表示用 |
| sort_desc | int unsigned | 不可 | 0 | 表示順（降順の意図。ただし**現行の Repository・Response は `sort_desc` で並べていない**。5 節の食い違い D8） |
| created_at / updated_at | datetime | 不可 | 現在時刻 | |

索引: 主キー `id`、`uk_mailbox_content (mst_mailbox_id, content_type, content_mst_id)`（**同じメールに同じ種別・ID の添付を 2 行持てない**。同じものを 2 回渡したいときは `amount` で表す）、`deploy_key`。

### 2.5 `log_change_trx_mailbox`（log。trx と同じシャード DB）

PITR の変更ログ（`trx_mailbox` の変更前後を JSON で持つ。`operation_type`・`before_data`・`after_data`・`reason` ほか）。`trx_mailbox` の変更は `UseCaseTrait::executeWithTransaction()` の `flush()` で、共通の仕組み（`TrxChangeLogger`）が同じトランザクションの中でここへ書く（読んだ）。メール専用のログ表は他に無い。**この機能で新しいログの表・書き込みは足さない**（overview N9 の仮置きのまま）。受け取りの付与側のログ（アイテム・ウォレット等）が付与の共通処理から出るかは**未確認**（付与先の機能の責務で、メール側では扱わない）。

## 3. ER 図

```mermaid
erDiagram
    sys_player ||--o{ trx_mailbox : "sys_player_id（宛先。シャードキー）"
    mst_mailbox ||--o{ trx_mailbox : "mst_mailbox_id（文字列の参照）"
    mst_message ||--o{ mst_mailbox : "mst_message_id"
    mst_message ||--o{ mst_message__l10n : "mst_message_id（language ごと）"
    mst_mailbox ||--o{ mst_mailbox_content : "mst_mailbox_id（content_type, content_mst_id）"
    trx_mailbox ||--o{ log_change_trx_mailbox : "trx_mailbox_id（PITR ログ）"
```

| 接続 | テーブル | この機能での読み書き |
| --- | --- | --- |
| trx（プレイヤーのシャード） | `trx_mailbox` | 読む（5 API）／書く（`open`・`receive`・`receive_all`・`lock`）。`is_delete` はバッチだけが書く |
| mst | `mst_mailbox`・`mst_mailbox_content`・`mst_message`・`mst_message__l10n` | 読むだけ（一覧のとき展開。受け取りのとき添付を引く） |
| log（shardN と同じ DB） | `log_change_trx_mailbox` | 共通の仕組みが書く |
| trx | `trx_player` | 読むだけ（一覧でテンプレートの `{player.*}` 展開のために読む） |

## 4. シャード方針・排他に関わる DB の事実

| 事項 | 内容 |
| --- | --- |
| 行の場所 | `trx_mailbox` は宛先プレイヤーのシャードにある。API は `ApiSession` のシャード（認証したプレイヤー）だけを読み書きする |
| `id` の範囲 | AUTO_INCREMENT のため、`trx_mailbox_id` は**シャード内でだけ一意**。単体の API は `selectById`（主キー）で引いて、行の `sys_player_id` が認証したプレイヤーと一致するかを必ず見る。他人の行・存在しない行・別シャードの行は、どれも MAILBOX_NOT_FOUND（区別しない。他人の存在を教えない） |
| 同じ行を書くもの | 本人の API（`open`・`receive`・`receive_all`・`lock`）と、期限切れバッチ `mailbox:delete-expired`（毎日 03:00・`routes/console.php`）。バッチは `player.lock` の**外**で動く |
| 更新の仕方 | 更新は Repository のキューに積み、コミット前に `flush()` が**変わった列だけ**を UPDATE する（`OperationCollector` の `getDirty()`）。したがって、`receive` が `is_received`・`received_at` だけを書く間にバッチが `is_delete` を立てても、`is_delete` を巻き戻さない（読んだ） |
| 行ロック | `lock` と バッチは `selectByIdForUpdate`（`FOR UPDATE`）で読み直してから判定・更新する（現行）。`open`・`receive` は**現行は行ロックなし**。変更後の扱いは [sequence.md](sequence.md) の 6 節と [api.md](api.md) の 9 節（N7 の既定案: `open`・`receive`・`receive_all`（ID 指定）も `FOR UPDATE` で読む。仮置き（人の確認待ち）） |
| バッチ | 全シャード（`database.pitr.active_shard_connections`）を走査。候補は `is_delete = 0 AND is_protected = 0 AND expires_at IS NOT NULL AND expires_at <= 現在`。1 回の合計が `--limit`（既定 1,000）。行ごとに `FOR UPDATE` で再判定して `is_delete = 1`（論理削除）。**行は消さない**（`trx_mailbox` の物理削除は現行どこにも無い。増え続ける。未確認ではなく、読んだ範囲では物理削除の経路が見つからない） |
| 期限の判定 | 一覧・一括は `expires_at` が NULL か未来なら期限内。`isExpired()` は `expires_at` が NULL なら偽（無期限）、そうでなければ `expires_at < 現在`（`ClockUtility::isPast`）。**境界**: 一覧の SQL は `expires_at > 現在` を期限内、`isExpired()` は `expires_at < 現在` を期限切れとするので、`expires_at` がちょうど現在と同じ秒のときだけ、どちらにも当たる（一覧からは消え、`isExpired()` は偽）。実害は 1 秒の窓。**変更後は期限の判定を `isExpired()` に統一し、一覧・未読数の SQL を `expires_at >= 現在` に揃える**（仮置き（人の確認待ち）。[api.md](api.md) 6.3.1。スキーマ・索引は変えない） |

## 5. マスターデータの扱い

| 項目 | 内容 |
| --- | --- |
| 配信 | `MasterDataExporter::listTableNames()` が `SHOW TABLES LIKE 'mst_%'` の全表を対象にし、親テーブル単位（`__l10n` は親と同じファイル）のグループにして配信 SQLite を作る。**除外リストは無い**（読んだ。`tool/app/Services/MasterDataExporter.php` の `listTableNames()`（161〜170 行付近）と `groupTables()`）。したがって `mst_message`（+ l10n）・`mst_mailbox`・`mst_mailbox_content` は、他のマスターと同じ手順でクライアントへ配信される。overview 8 節の「配信対象かは未確認」は、**配信される**で確定（読んだ。配信の実行は未確認） |
| クライアントの使い方 | メール画面はこれらを読まない方針（overview 2 節）。名称が要る添付（アイテム等）は `mst_item` 側から引く |
| 版 | mst は版ごとの DB（`mst_database`）。`ResolveMasterVersion` がリクエストの頭で切り替えるので、メールの API はその版のメールのマスターを読む |
| 追加・更新 | マスターの編集は tool の取り込み（`MasterImportService`。`mst_mailbox_content` の id は `{親}:{content_type}:{content_mst_id}` の規則で検証）。メールを作る側（運営ツール・各機能からの配信）は対象外（Q11） |
| id の規約 | 上のとおり、4 テーブルとも AUTO_INCREMENT を使っていない（`MstNoAutoIncrementIdTest` に抵触しない。変更なし） |

### 食い違い（実装を確かめて分かったこと）

| # | 要件・全体設計の記述 | 実装 | 扱い |
| --- | --- | --- | --- |
| D5 | 要件の「数値・ルール」・overview 9 節 D2: 添付物の種別は 13 種（`diamond` を含む） | `ContentType` は **12 種**（`diamond` は無い。無償ダイヤは `item` + `free_diamond`。free-diamond-item の設計）。`mst_mailbox_content.content_type` の ENUM も同じ 12 種で、`diamond` を入れようとすると `Data truncated for column 'content_type'` で拒否される（**実行**で確認） | 実装を正とする。要件・overview の「13 種」は誤り（人が直す。この文書では 12 種と書く） |
| D3 の追記 | overview D3: 未知の種別は一覧で出せるが受け取れない、が起こりうる | `content_type` が ENUM のため、**未知の種別の行は mst に入らない**（`foo` の挿入は同じく拒否される。**実行**で確認）。未知の種別が現れるのは、ENUM を直さずに `ContentType` だけを変えた場合など、スキーマとコードが食い違ったときだけ | 現行のまま。`ListResponse` のフォールバック（ラベル＝種別そのもの・アイコン＝空文字）と、受け取りの MASTER_DATA_NOT_FOUND は残す（防御）。ENUM に種別を足すときは `ContentType` と同時に直す、を S3 のコメントに書く |
| D8 | `mst_mailbox_content.sort_desc` は「表示順（降順）」 | `MstMailbox::contentCollection()` は並びを指定せず、`ListResponse` も `sort_desc` で並べない（DB の返す順。実質は主キー順）。**`sort_desc` は返すだけで、サーバーは並べ替えに使っていない**（読んだ） | 現行のまま（クライアントは返った `sort_desc` で並べるかを S4 で決める）。サーバー側で並びを固定するか（login-bonus-calendar の `sort_desc` 固定と同じ扱い）は、人の確認待ちの仮置きとして**固定しない**（要件に無い。overview N10 の方針） |

## 6. マイグレーション方針

- **今回の変更でスキーマ変更は要らない**（1 節）。マイグレーションの追加・既存 create ファイルの書き換えは無い。DB の作り直し（`make migrate-fresh`・`make seed`）も不要。
- 変更後の挙動の検査（期限切れ・削除済み・重複 ID・付与の失敗）は、既存の列（`expires_at`・`is_delete`・`is_received`）と既存の索引で足りる。
- 既存データの移行は無い（挙動の変更だけで、行の意味は変わらない）。**ただし、変更後に「期限切れなのに `is_received = 0` の行」を受け取ろうとすると拒否される**（C1）。この行はバッチが `is_delete = 1` にするまでの間（最大で約 1 日）の窓にだけ存在する。
- ロールバック: コードの変更だけなので、コードを戻せば元の挙動に戻る（DB の巻き戻しは不要）。

## 7. 録画用シーダー（C6。S3 で作る）のデータ設計

メールを作る処理が現行に無い（overview 6 節）ので、動作確認・録画にはシーダーが要る。置き場は録画用シーダーの方式（`api/database/seeders/Recording/Scenarios/`。基底 `RecordingScenarioSeeder`＝環境ガード・追加専用・冪等）。**ここでは何を入れるかだけを決める**（コードは S3）。

| 種類 | テーブル | 内容 |
| --- | --- | --- |
| 文言 | `mst_message`・`mst_message__l10n`（`ja`） | メールの種類ごとに 1 行ずつ。タイトル・本文。`custom_params` を使うテンプレートは入れない（置換値を書く処理が無く、`{player.name}` 等は空になる可能性があるため。未確認） |
| メール定義 | `mst_mailbox` | カテゴリ 2〜3 種・優先度 3 種・送信者 `system` |
| 添付 | `mst_mailbox_content` | `gold`・`item`（既存の `mst_item`。`free_diamond` を含む）・`stamina` など。`content_quantity` が 1 以外の行を 1 つ（D1・N1 の確認用）。添付なしのメールも用意（`mst_mailbox_content` に行を作らない） |
| 受信箱 | `trx_mailbox`（プレイヤーのシャード） | 未読・既読・受け取り済み・ロック済み・期限が近い（`expires_at` が数分後）・期限切れ（`expires_at` が過去で `is_delete = 0`。C1 の確認用）・論理削除済み（`is_delete = 1`。C2 の確認用）・無期限（`expires_at` NULL） |

- **id の規則**: mst の id は安定した文字列（接頭辞 `rec_mail_` など）。`mst_mailbox_content.id` は `MstMailboxContent::makeId` で作る。冪等のため `updateOrInsert`（mst は `master` 接続。`RecordingLoginBonusSeeder` と同じ）。
- **録画用の版（`7777777777`）の DB への入れ方（S3 で確かめた）**: artisan の `master` 接続は基底 DB を指し、`RecordingLoginBonusSeeder` と同じく基底 DB へ書く。基底 DB に入れた行は、build した版の DB には入らない（tool の `MasterVersionDatabase::createFromBase` が複製するのは表定義だけで、行は `loadFolded` が build の折り畳み結果＝シートの採用行から入れる）。API は版の DB を読むので（`CurrentMasterVersion`）、API から見えるのは、いまの版が基底 DB のときだけ（いまの開発 DB は最新の版が基底 DB を指す）。いまの版が別の DB のときは、その版の master DB へ別途入れる必要がある（シーダーはやらない）。
- **trx の入れ方**: 対象プレイヤー（`RECORDING_PLAYER_MY_ID` の方式。`RecordingLoginBonusProgressSeeder` と同じ）のシャードへ書く。`trx_mailbox.id` は AUTO_INCREMENT なので、冪等のためには `sender_name` や `custom_params` にマーカーを入れる、または `mst_mailbox_id`（録画用の接頭辞）で既存行を探して作り直す。方式は S3 で決める。
- リセット（`RecordingResetSeeder`）に、録画用の接頭辞のメールの削除を足す（S3）。
