# お知らせ（information）DB 設計（S2）

機能 `information` のサーバー側 DB 設計。**新規の機能**で、system DB に新しいテーブル `sys_information` を 1 つ足す。実装はまだ無い（S3）。この文書の「現行」はコードを読んで確かめた事実で、実行して確かめていないことは「未確認」と書き、確かめる段階（S3 など）を添える。

- 要件: `Nexus/docs/requirements/information.md`（**仕様の正本**。F / Q の節記号で指す）、全体設計: `Nexus/docs/design/information/overview.md`（マージ済み。N1〜N13・Q2〜Q7 はそこの記号）
- API: [api.md](api.md)、シーケンス: [sequence.md](sequence.md)
- DB 全般の規約: `.claude/database.md`
- 凡例: 「読んだ」= コードを読んだだけ。「未確認」= 読んでも実行してもいない（確かめる段階を添える）。「仮置き」= AI が既定案で決めたもの（人の決定ではない。人の確認が望ましい）。サーバーは main `05e01748` 時点。

## 1. 結論

| 項目 | 内容 |
| --- | --- |
| 追加するテーブル | `sys_information`（system DB・接続 `system`）1 つだけ。mst・trx・log のテーブルは足さない |
| 名前 | `sys_information`（N1 の仮名のまま確定）。`sys_agreement` は流用しない（列の意味が違う。overview 4.1 節） |
| カラム | `id`・`title`・`category`・`url`・`display_order`・`start_at`・`end_at`（null = 無期限）・`created_at`・`updated_at`（2 節） |
| category | 列は `varchar(32)`・NOT NULL。値は PHP の enum `App\Domain\Information\Constants\InformationCategory`（`important` / `event` / `maintenance` / `bug`）。**DB の ENUM 型は使わない**（sys の規約。3 節） |
| 索引 | `idx_category_display_order (category, display_order, start_at)`（カテゴリごとに並べて上位 10 件を取る形に合わせる。2.2 節） |
| 公開判定 | `start_at <= 現在 AND (end_at IS NULL OR end_at > 現在)`。現在は リクエスト時刻 `ApiSession::getNow()` を `Y-m-d H:i:s` にした文字列（UTC。サーバーの CLAUDE.md の規約）。DB の日時は UTC で入れる（4 節） |
| 上限 | カテゴリごとに 10 件。**定数**（N13 の既定案どおり。`InformationConst::LIST_LIMIT_PER_CATEGORY`）。取り方は「カテゴリごとのクエリ」（5 節） |
| キャッシュ | 通さない（N8）。`selectWithoutCache()` で読む（6 節） |
| シャード | 関係しない（sys は 1 つの DB。全員共通の読み取りだけ。7 節） |
| マスターデータ | 関係しない（mst ではない。マスターの版・配信 SQLite に載らない。8 節） |
| マイグレーションの置き場 | `api/database/migrations/system/`（**決定（人 2026-12-05）: `api/` 側のまま**。`.claude/database.md` 3 節の「機能のパッケージに書く」との食い違いは、人が `api/` 側のままと決めた。9 節） |
| 録画用シーダー | 10 節（何を入れるか。作るのは S3） |
| ER 図 | 3 節 |

### 規約との差

| 規約（`.claude/database.md`） | この設計 |
| --- | --- |
| 「テーブルは機能を持つパッケージのマイグレーションに書く。`api/database/migrations/` には Laravel 標準テーブルと `log_action_*` だけがある」（3 節） | `api/database/migrations/system/` に置く（**決定（人 2026-12-05）**: 食い違いは承知のうえで `api/` 側のまま）。**事実の記述と指示が混ざった文**で、`api/database/migrations/system/` 自体は置き場所の表に載っている（読んだ）。サーバーの `.claude/database.md` 3 節の側に例外の注記を足すかは、S3 の PR で扱う（この設計の PR では `.claude` を直さない） |
| sys / trx / log に ENUM を使わない | 守る。`category` は `varchar(32)`、取りうる値はコメントに列挙し、検証は PHP の enum |
| 整数列は `boolean` 以外 BigInt | `display_order` は BIGINT。`id` は `$table->id()`（BIGINT UNSIGNED AUTO_INCREMENT） |
| 外部キー制約を張らない | 他テーブルへの参照が無い |
| 日時は `dateTime`、`created_at` / `updated_at` を明示 | 守る |
| 全カラムに `->comment()` | 付ける |

## 2. テーブル定義（新規）

### 2.1 `sys_information`（sys）

運営が管理する運用データ。行は運営が手で登録する（SQL またはシーダー。登録の画面は対象外）。**全員共通**で、プレイヤーごとの状態（既読など）は持たない（既読は端末。F5）。

| 列 | 型 | null | 既定 | 説明 |
| --- | --- | --- | --- | --- |
| id | bigint unsigned（AUTO_INCREMENT） | 不可 | - | 主キー。API の `sys_information_id`。端末の既読の鍵になる（クライアントが ID を保存する）ので、**一度払い出した ID は再利用しない**（行を消して同じ ID を入れ直さない） |
| title | varchar(255) | 不可 | - | 一覧に出すタイトル。日本語のみ（言語ごとの出し分けは対象外） |
| category | varchar(32) | 不可 | - | カテゴリ（`important`・`event`・`maintenance`・`bug`）。コメントに値を列挙する |
| url | varchar(500) | 不可 | - | 本文（HTML）の場所。`/` で始まる相対パス（例 `/information/2026-12-05-maintenance.html`）か、絶対 URL（`http://`・`https://`）。長さは `sys_agreement.url` と同じ |
| display_order | bigint | 不可 | 0 | 表示順。**大きいほど先**（降順。Q6）。0 は既定。負の値も許す（符号付き） |
| start_at | datetime | 不可 | - | 公開開始（この日時以降に公開）。UTC |
| end_at | datetime | **可** | NULL | 公開終了（この日時になると公開をやめる。`end_at` ちょうどは非公開）。NULL = 無期限。UTC |
| created_at | datetime | 不可 | 現在時刻 | `CURRENT_TIMESTAMP` |
| updated_at | datetime | 不可 | 現在時刻 | `CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` |

**主キー**: `id`。一意制約は置かない（同じ `url` を複数の行が指してよい。録画用シーダーの本文の共用に使う。10 節）。

**列名の決め方**（`start_at` / `end_at` は**決定（人 2026-12-05。台帳の確認事項 N10「start_at・end_at」）**。全体設計 N10 の「`published_at` に揃える方向」は、この決定で読み替える。`display_order` の名前は N9 の判断）:
- 公開開始・公開終了は `start_at` / `end_at`。根拠: `.claude/database.md` の「列名は `*_at`（`start_at` / `end_at`）」と、同じ意味（NULL の `end_at` = 無期限、`end_at` ちょうどは終了後）を持つ `sys_maintenance` の判定（`SysMaintenanceRepository::selectCurrentMaintenance`。`end_at` が NULL または `> now`。読んだ）。overview N10 が「`published_at` に揃える方向」と書いていたが、`sys_agreement.published_at` は「この日時以降に初回ログインした人に出す」意味で終了を持たないため、開始と終了を対にして `start_at` / `end_at` にした。API の項目名も同じ（api.md）
- `display_order` は mst の `sort_desc`（降順の意図の列。`mst_mailbox_content`）と意味は同じだが、`_desc` は名前から向きが分かりにくいので使わない。向きは列のコメントと api.md に書く

**値の検証**: `category` の値は PHP の enum（`InformationCategory`）が定義する。DB は検査しない（ENUM を使えないため）。**手で登録した行の `category` が enum に無い値（綴りの誤りなど）だと、その行は一覧に出ない**（5 節のとおり、カテゴリごとに enum の値でクエリするため）。エラーにもならない。登録の手順（SQL・シーダー）には有効な値を書く（10 節）。`url`・`start_at`・`end_at` の整合（`start_at < end_at` など）も DB は検査しない（`start_at >= end_at` の行は永久に非公開になるだけ）。

### 2.2 索引

| 名前 | 列 | 目的 |
| --- | --- | --- |
| PRIMARY | `id` | 主キー |
| `idx_category_display_order` | `(category, display_order, start_at)` | 5 節のクエリ（`category = ?` で絞り、`display_order DESC, start_at DESC` で並べて 10 件）に合わせる |

- 公開中かの条件（`start_at <= ? AND (end_at IS NULL OR end_at > ?)`）は索引の先頭の列ではなく、索引の順に読みながら行を飛ばす形になる（`end_at` を索引に入れても、`OR … IS NULL` を含む条件は絞り込みに効きにくい。一般論で、実測はしていない）。**行数が小さい前提**（運営が手で登録する告知で、1 年に数百行程度の想定。想定であって実測ではない）なので、この索引で足りる、が設計判断。
- 使われ方は 5 節の 1 種類だけ（主キーでの単体読みも、一覧以外の検索も無い）。索引を足す理由が他に無いので足さない。
- 実際の実行計画（`EXPLAIN`）は**未確認**。S3 で実 DB に流して、`type`・`key`・`rows` を確かめる（テーブルが空に近いと MySQL が全件走査を選ぶことがあり、その場合は参考にならない。録画用シーダーの 55 行前後で見る）。

### 2.3 Model・Repository（置き場所。S3 で作る）

| 種類 | クラス | 備考 |
| --- | --- | --- |
| Model | `App\Models\System\SysInformation`（`_BaseSys`） | `sys_agreement` の `SysAgreement` と同じ作り: 読み取り専用（setter なし）。`$selectKeys = ['id']`。`toResponseArray()` で一覧の 1 件を返す（api.md） |
| Repository | `App\Repositories\System\SysInformationRepository`（`_BaseSysRepository`） | `selectPublishedByCategory(string $now, InformationCategory $category, int $limit)` を持つ。`selectWithoutCache()` で読む（6 節） |
| 定数 | `App\Domain\Information\Constants\InformationCategory`（string の enum）・`InformationConst` | `Mailbox\Constants\Category`・`LoginBonus\Constants\LoginBonusConst` と同じ置き方（読んだ） |

`NoFullTableSelectOnSystemTest`（`api/tests/Architecture/`）は、sys の Repository に `Model::all()` と、条件なしの `newQuery()->get()` を書くことを禁じる（読んだ）。`selectPublishedByCategory` は条件（category・公開中）と `limit` を必ず付けるので該当しない。**sys テーブルの全件取得を避ける規約**に合っていることが、この設計の前提（5 節で「全件を読んで PHP で絞る」案を採らない理由）。

## 3. ER 図

```mermaid
erDiagram
    sys_information {
        bigint_unsigned id PK "AUTO_INCREMENT。API の sys_information_id。端末の既読の鍵"
        varchar_255 title "一覧のタイトル"
        varchar_32 category "important/event/maintenance/bug。ENUM 型ではない"
        varchar_500 url "本文の場所。相対パス or 絶対 URL"
        bigint display_order "大きいほど先。既定 0"
        datetime start_at "公開開始（UTC）"
        datetime end_at "公開終了（UTC）。NULL=無期限"
        datetime created_at
        datetime updated_at
    }
```

他のテーブルとの関係は無い（外部キー・文字列の参照とも）。`sys_player`・`trx_*` を参照しない（プレイヤーごとの状態を持たないため。overview 3 節）。

## 4. 日時とタイムゾーン（N9）

- DB の日時は **UTC**（`api/config/app.php` の `timezone` が `UTC`。`.claude/database.md` 5 節。読んだ）。型は `dateTime`（`timestamp` は使わない）。
- 「現在」は、リクエスト時刻 `ApiSession::getNow()`（CarbonImmutable）を `Y-m-d H:i:s` の文字列にしたもの（サーバーの CLAUDE.md「リクエスト時刻は `ApiSession::getNow()`」。`HomeUseCase` もこれを使う）。`now()` や Carbon を直接使わない（規約）。`sys_agreement` の `selectRequiredPublishedUntil` は `ClockUtility::nowToString()` の文字列を渡している（読んだ）。どちらも同じ形式の文字列で、`ClockUtility::setNow()` のデバッグ時刻にどちらが従うか（`ApiSession` の `now` の設定元）は**未確認**（S3 で確かめ、テストで時刻を固定するのに使う）。list・login とも認証後なので `ApiSession::getNow()` が使える（`ApiSession::getNowValue()` の例外メッセージが、認証ミドルウェアの適用を前提にしている。読んだ）。
- 比較は `start_at <= :now`（開始ちょうどは公開）と `end_at > :now`（終了ちょうどは非公開）。`sys_maintenance` の `start_at <= now`・`end_at > now`（または NULL）と同じ向き（読んだ）。
- **手で登録するとき、日時は UTC で入れる**（日本時間で入れると 9 時間ずれる。運用上の注意。SQL 例・シーダーのコメントに書く）。
- API の応答の日時は DB の値を `Y-m-d H:i:s` の文字列（UTC。タイムゾーン表記なし）で返す（`SysAgreement::getPublishedAt` と同じ。`getDateAttributeString`。読んだ）。クライアントの表示（公開日）への変換は S4。

## 5. 「カテゴリごとに 10 件」の取り方（SQL の方式。Q4・Q6・N13）

### 5.1 DB のバージョン（使える書き方の確認）

`docker-compose.yml` の DB コンテナは `image: mysql:26.7`（sys は `db-system`。読んだ）。**ウィンドウ関数（`ROW_NUMBER() OVER (PARTITION BY …)`）は MySQL 8.0 以降の機能**だが、実際に使っている MySQL のバージョンは `docker-compose.yml` のタグ以上のことを確かめていない（**未確認**。S3 で `SELECT VERSION()` を確かめる）。TiDB モード（`DB_IS_TIDB=true`。`.claude/database.md` 1 節）では trx/log の主キーだけが変わり、sys は同じ（読んだ）が、本番の TiDB のバージョンは設計に書かれていない。

**ウィンドウ関数は使わない**。理由: 4 カテゴリ × 10 件と件数が少なく、不要なため（Eloquent の `limit` で書けて、`NoFullTableSelectOnSystemTest` にも触れない）。バージョンの未確認は理由にしない。

### 5.2 方式: カテゴリごとのクエリ（採用）

`InformationCategory::cases()` の 4 つそれぞれについて、次の形で 1 クエリずつ読む（計 4 クエリ。**1 回の login / list で 4 回の SELECT**）。

```sql
SELECT * FROM sys_information
 WHERE category = :category
   AND start_at <= :now
   AND (end_at IS NULL OR end_at > :now)
 ORDER BY display_order DESC, start_at DESC, id DESC
 LIMIT 10;
```

- 並び: Q6 の仮置き（表示順の降順、同じなら公開開始の新しい順）に、**`id` の降順を最後に足した**（同点でも決まった順にし、どの 10 件かが再現できるようにするため。Q6 を超えた仮置き。**戻し先**: 台帳の確認事項 Q6 に載せる）。
- 上限 10 は `InformationConst::LIST_LIMIT_PER_CATEGORY`（N13: **定数**。設定値にしない）。理由: 人が決めた固定の値で、環境ごとに変える理由が無い。変えるときはコードの変更（レビューの対象）にする。
- 上限を超えた古いお知らせは一覧に出ない。**行・本文のファイルは残る**（読まれないだけ。消さない）。公開中の件数が多いカテゴリで、上位 10 件に入らなかった行を運営が見落とさないよう、運用で「カテゴリの公開中は 10 件まで」と周知するのが望ましい（設計の範囲外）。
- カテゴリが enum に無い値の行は、どのクエリにも当たらないので読まれない（2.1 節）。

### 5.3 採らなかった方式

| 方式 | 採らない理由 |
| --- | --- |
| 公開中の全行を 1 回で読み、PHP でカテゴリごとの上位 10 件を取る | 公開中が数百行になりうる行を毎回読む。sys の全件取得を避ける規約の趣旨（`selectWithoutCache()` に条件と件数の上限を付ける）に合わない |
| ウィンドウ関数（`ROW_NUMBER() OVER (PARTITION BY category …)`）で 1 クエリ | 4 カテゴリ × 10 件では不要（効果が小さい） |
| `UNION ALL`（4 つの SELECT を 1 往復にまとめる） | 件数が少ないので往復を減らす効果が小さく、組み立てが複雑になる。性能が問題になったら検討（実測はしていない） |

### 5.4 全体の並び

4 つのクエリの結果（最大 40 件）を 1 つに集め、**PHP で全体を `display_order` 降順 → `start_at` 降順 → `id` 降順に並べ直して返す**（仮置き。api.md 4 節）。クライアントはサーバーの順のまま出し、カテゴリで絞るときもその順を保つ（カテゴリ内の並びは Q6 と一致する）。

## 6. キャッシュ（N8）

- **通さない**。`SysInformationRepository` は `selectWithoutCache()`（`_BaseSysRepository` が提供。`Model::on($this->connection)` のクエリを返し、Redis もメモリのキャッシュも使わない。読んだ）で読み、`queryOrMemory()` は使わない。規約の `SysAgreementRepository::selectRequiredPublishedUntil` が「キャッシュを通さない」で作られているのと同じ（読んだ）。理由: 公開期間・公開終了の変更をすぐ反映する（N8）。
- 例外的に Redis キャッシュを使う sys の Repository もある（`SysMaintenanceRepository::selectCurrentMaintenance`。キャッシュキーと TTL を持つ）が、お知らせは同じにしない（読んだ）。
- **login のたびに読む負荷**: 事実の範囲で、1 回の login（と 1 回の `POST /information/list`）につき、`sys_information` への SELECT が 4 回増える（5.2 節）。どれも `category` で絞って `LIMIT 10` で、行数は小さい想定（2.2 節）。プレイヤーごとの読み書きは無く、全員共通の読み取りだけ。**login 全体の負荷への影響は測っていない**（未確認。気になるなら S3 の後に login の所要時間を `scripts`・`.claude/skills/api-latency` で測る。ここでは測らない）。
- **お知らせの読み取りが失敗しても login は成功する**（決定。人 2026-12-05。api.md 2.2 節 N12）。`HomeUseCase` が例外を捕まえてログに出し、`information_list` を `[]` で返す。`sys_information` のテーブル未作成・列の不整合などでも login は止まらない（代償: 障害に気づきにくい。ログ・監視の前提。api.md 2.2 節）。
- 上の負荷が問題になったら、キャッシュを足す（TTL 付き。公開期間の反映が TTL 分遅れる）か、4 クエリを 1 クエリにまとめる。今は足さない（仮置き）。

## 7. シャード方針・排他

- `sys_information` は system DB（接続 `system`。`_BaseSys` が固定。`.claude/database.md` 1 節）に置く。全員共通で、プレイヤーのシャード（`shardN`）には何も書かない・読まない。`ApiSession` のシャード解決（`sys_player_id`）は要らない。
- シャードをまたぐ処理は無い。
- **書き込みは API に無い**ので、行ロックも `executeWithTransaction()` による書き込みも要らない。運営が行を足す・直す操作は DB へ直接行う（トランザクション・排他の設計は対象外）。
- 同じプレイヤーのリクエストの直列化（`player.lock`）は、読み取りの `list`・login にも掛かる（api.md 2 節。N11）。

## 8. マスターデータの扱い

- `sys_information` は **mst ではない**（運営が管理する運用データ。マスターの版に載せない。overview 4.1 節）。mst の版の DB（`-master-{deploy_key}-{HASH16}`）にも、クライアントへ配信する SQLite にも入らない。配信 SQLite の対象は `mst_%` のテーブルで、sys は対象外（mailbox の db.md 1 節の記述と、`.claude/database.md` 7 節の「配信管理テーブルは sys にある」の区別から。`mst_%` 以外が配信対象にならないことを `master:build` のコードで確かめてはいない。**未確認**。`sys_information` は名前が `mst_` で始まらないので対象外のはず、が根拠で、S3 のレビューで確かめる）。
- カテゴリ・表示ラベルは**マスターにしない**（PHP の enum で持つ。Q3 の決定「サーバーの定義（enum 相当）」）。**クライアントへの配信もしない**: 応答は `category` のコードだけで、ラベルは載せない（クライアントが固定文字で持つ。overview 2 節）。ただし、コードと表示ラベルの対応は設計で決めておく（下表。S4 のクライアント設計が参照する）。

| 内部の値（`category`） | enum の case | 表示ラベル（日本語・クライアントが固定文字で出す） |
| --- | --- | --- |
| `important` | `IMPORTANT` | 重要 |
| `event` | `EVENT` | イベント |
| `maintenance` | `MAINTENANCE` | メンテナンス |
| `bug` | `BUG` | 不具合 |

- 値の決め方（仮置き。Q3 は「内部の値と表示ラベルは S2 で決める」）: DB に入る文字列は**スネークケースの英語**（`.claude/database.md` 5 節「値のケースと ENUM」）。「不具合」は `bug`（`trouble`・`issue` などの案から、短く、運営の「不具合のお詫び」に近い語を選んだ）。enum の case の並び（`important`・`event`・`maintenance`・`bug`）は要件の並びと同じで、5.2 節のクエリの順になる（応答の最終的な並びには影響しない。5.4 節）。
- 廃止したカテゴリ: `gacha` は廃止した（人の指示、2026-12-05）。過去に `gacha` で入った行が DB に残っていても、enum にない値なので一覧に出ない（2.1 節。エラーにもならない）。`category` 列のコメントの文言は、既に流したマイグレーションと合わせるためには直さず、新しいマイグレーションも足さない（スキーマは変わらない）が、ファイルのコメントだけは現在の 4 つに直してある
- 未知のコード（将来サーバーが足したカテゴリを古いクライアントが受け取る）は、クライアントが汎用ラベルにして落ちない（overview 2 節）。サーバーはカテゴリを足したときに、クライアントを先に直す必要は無い。

## 9. マイグレーション方針（N2）

| 項目 | 内容 |
| --- | --- |
| 置き場所 | `api/database/migrations/system/2026_01_01_000001_create_information_tables.php`（新規ファイル。ファイル名は `.claude/database.md` 3 節の `create_{機能}_tables.php` に合わせる。S3 で作る） |
| 流し方 | 既存の `make migrate`（`sys` グループ。`--database system` で流す）。**接続名はマイグレーションに書かない**（規約。`Schema::create('sys_information', …)`）。`AppServiceProvider` が `database_path('migrations/system')` を読み込んでいる（`api/app/Providers/AppServiceProvider.php`。読んだ）ので、パスの登録は要らない |
| 既存ファイルへの変更 | しない（新規ファイルを足すだけ）。`.claude/database.md` 3 節の「既存ファイルを書き換えてよい期間」は、既存の `create_*_tables.php` を直す話で、**新しいテーブルは新しいファイルで足す**ので、凍結前後どちらでも同じ手順 |
| `down()` | `Schema::dropIfExists('sys_information')` |
| データ移行 | なし（新しいテーブル。空で始まる） |
| テスト DB | 指紋の変化で自動的に作り直される（`.claude/database.md` 3 節。読んだ） |

### 9.1 `api/` 側に置く理由と、規約との差（N2。決定（人 2026-12-05））

全体設計 N2 は「設計で新しく出たもの（仮置き）」で、既定案は「`api/` 側に置く」だった。**人が `api/` 側のままと決めた（2026-12-05。「N2 は api 側のまま」）**。置き場所の細部は S2 の宿題だった。実物を読んで確かめた事実:

- `sys_agreement` のマイグレーションは `packages/nexus-agreement/database/migrations/system/`、`sys_maintenance` は `packages/nexus-maintenance/database/migrations/system/` にある（読んだ）。一方、Model（`SysAgreement`・`SysMaintenance`）と Repository は **`api/app/` に置く**（パッケージは契約と DTO だけを持つ）。パッケージにする理由は「他のタイトルへ持ち出せる汎用実装」（`.claude/architecture.md` 1 節）。
- パッケージにするには、`api/composer.json` の `repositories` と `require` への追加、`PackageLayerTest` の `LAYERS` への層の記載、`composer.lock` の更新が要る（`.claude/architecture.md` 6 節。読んだ。作業量と影響は**未確認**）。お知らせは Domain を `api/app/Domain/Information/` に置き、他の機能・他のタイトルから使わない小さい機能。
- `.claude/database.md` 3 節の置き場所の表は `api/database/migrations/system/` を有効な置き場所として載せ（読んだ）、`AppServiceProvider` もそこを読み込む。ただし、同じ節の「テーブルは機能を持つパッケージのマイグレーションに書く」の一文は、`api/` に置くことと食い違う。**この食い違いは、人が `api/` 側のままと決めた（決定。人 2026-12-05）**。サーバーの `.claude/database.md` 3 節に例外の注記（「お知らせのように他から使わない小さい機能は `api/database/migrations/` に置いてよい」など）を足すかは、**S3 の PR で扱う**（この設計の PR では `.claude` を直さない）。
- 将来、お知らせを他のタイトルへ持ち出す、または platform の部品（`nexus-notification`・`nexus-mailbox` と並べる）にするときは、パッケージへ移す（マイグレーションのファイルを `packages/nexus-information/database/migrations/system/` へ移す。`migrations` テーブルに記録済みのファイル名が変わらなければ再実行されない、ことは**未確認**）。

## 10. 録画用シーダーのデータ設計（N6。S3 で作る）

方式は規約と同じ録画用シーダー（`api/database/seeders/Recording/README.md`。読んだ）。**ここには入れるものだけを決める。作るのは S3**。

- クラス: `Database\Seeders\Recording\Scenarios\RecordingInformationSeeder`（`RecordingScenarioSeeder` を継承。環境ガード・冪等・マーカー付きの行だけを触る、を守る）。`RecordingResetSeeder` に、マーカー付きの `sys_information` の行の削除を足す（`README.md` のシナリオ一覧・`seed-recording-reset` の説明も直す）。
- マーカー: `title` が `[REC]` で始まる行（`sys_maintenance` の `MAINTENANCE_TITLE_PREFIX` と同じ方式。新しい定数 `INFORMATION_TITLE_PREFIX = '[REC]'` を基底クラスに足す）。
- 冪等: `title`（マーカー付きで、シーダー内で一意）をキーに `updateOrInsert`。何度流しても同じ行数・**同じ `id` のまま**（`id` を保つ理由: 端末の既読が `id` を鍵にするので、流し直しで既読の動作確認が壊れないようにするため。リセットして入れ直すと `id` は変わる）。
- プレイヤーに依存しない（全員共通。`RECORDING_PLAYER_MY_ID` は不要）。
- **既定（`make seed-recording`）には入れない**（仮置き）。理由: login の応答に一覧が載り、ホームの未読バッジが出るので、他の撮影（title-to-home など）の画面が変わる。`make seed-recording-one SEEDER=RecordingInformationSeeder` で流す。

### 10.1 入れる行（`start_at` / `end_at` は固定の遠い過去・未来にし、現在に依存させない）

| 種類 | 件数 | 内容 | 一覧に出るか |
| --- | --- | --- | --- |
| 公開中・`important` | 2 | `start_at` = 2020-01-01、`end_at` = NULL（無期限の 1 件を含む）。`display_order` は 100・50 | 出る |
| 公開前 | 1 | `important`。`start_at` = 2099-01-01 | 出ない |
| 公開終了 | 1 | `maintenance`。`start_at` = 2020-01-01、`end_at` = 2020-01-02 | 出ない |
| **上限超過** | 12 | `event`。公開中（`end_at` = NULL）。`display_order` を 12・11・…・1 に振る（1 が最も低い）。タイトルに通し番号（`[REC] イベント 01`〜`12`） | 上位 10 件（`display_order` 12〜3）だけ出る。11 件目・12 件目（`display_order` 2・1）は出ない（行は残る） |
| 公開中・`maintenance` | 1 | `end_at` = NULL。`display_order` は 10 で、`event` の 03 と同点（`start_at` が新しい方が先） | 出る |
| 公開中・`bug` | 1 | `end_at` = NULL | 出る |

- 合計 18 行（出る行: important 2 + event 10 + maintenance 1 + bug 1 = **14 件**）。4 カテゴリすべてが出る。「0 件のカテゴリ」は作らない（全体 0 件の空表示は、`seed-recording-reset` の後で撮る）。
- 全体の並び（5.4 節）の確認のため、`display_order` はカテゴリをまたいで重なる値を含める（例: `important` 100・50、`event` 12〜3、`maintenance` 10 が `event` 03 と同点、`bug` 3 が `event` 10 と同点）。S3 で、期待する全体の順を表にしてテストに書く。
- `url`: 本文は 3 種類の HTML を共用する（行ごとにファイルを作らない）。すべて**相対パス**。うち **1 行（`maintenance`）だけ絶対 URL** にして、クライアントの URL の解決（絶対 URL はそのまま）を動画で確かめられるようにする。ただし開発環境から外部に届かないので、その行は取得に失敗する（F8 のエラーの確認に使える）。
- 本文の置き場所: `api/public/information/`（git 管理）。ファイル名は `rec-sample-*.html`（規約の `rec-sample-*.html` と同じ接頭辞。英数字・`.`・`-` だけ。例: `rec-sample-information-1.html`〜`-3.html`）。
- 本文のサンプル HTML: 許可タグ（`h1`〜`h3`・`p`・`ul`・`ol`・`li`・`strong`・`em`・`a`・`br`・`hr`。`docs/api/guides/terms_html.md`）だけで書き、冒頭に「これは開発・動作確認用のサンプルです」と明記する。3 種類の内容: ① 見出し・段落・リスト・太字（標準）、② 長めの本文（スクロールの確認。段落を十数個）、③ リンク（`a`）と `hr`・`br` を含む。`<meta charset="utf-8">` は必須（規約と同じ）。
- 配信: `docker/api-nginx/api-nginx.conf` は `root /var/www/html/public;` と `location / { try_files $uri $uri/ /index.php?$query_string; }`（読んだ）なので、`api/public/information/*.html` は存在すれば静的ファイルとして返る見込み。**実際に `curl` で取れることは未確認**（S3 で `curl -I` を確かめる。新規ディレクトリの配信は overview 4.3 節の宿題）。
- 手で登録するときの SQL 例（運用の資料。S3 の README に載せる）: `category` の有効な値と、日時は UTC で入れることを併記する。

### 10.2 本番の運用データ（参考）

録画用の行（`[REC]` 付き）は本番に入れない（`RecordingScenarioSeeder` が `local`・`testing` 以外では動かない。読んだ）。本番では、運営が HTML を配信先（CDN など）に置き、`url` を絶対 URL にして SQL で登録する（overview 4.1 節・4.3 節）。誤字修正・期間の変更は、ファイル名を新しくして `url` を差し替える（Q2 の決定）。期間の変更は `start_at`・`end_at` の UPDATE。取り下げるときは `end_at` を過去にする（行は消さない。端末の既読の ID を壊さないため）。

## 11. 確かめた場所

| 事実 | 場所 |
| --- | --- |
| `sys_agreement` の列・索引・マイグレーションの置き場 | `packages/nexus-agreement/database/migrations/system/2026_01_01_000001_create_agreement_tables.php` |
| `SysAgreement` が `api/app/Models/System/` にあり読み取り専用、Repository が `selectWithoutCache()` で読む | `api/app/Models/System/SysAgreement.php`、`api/app/Repositories/System/SysAgreementRepository.php` |
| `selectWithoutCache()` の実装（キャッシュなし）、全件取得の禁止 | `packages/nexus-core/src/Repositories/System/_BaseSysRepository.php` |
| sys の全件取得の静的検査 | `api/tests/Architecture/NoFullTableSelectOnSystemTest.php` |
| `sys_maintenance` の公開判定（`start_at <= now`・`end_at` NULL または `> now`） | `api/app/Repositories/System/SysMaintenanceRepository.php` |
| `api/database/migrations/system` の読み込み | `api/app/Providers/AppServiceProvider.php`（`loadMigrationsFrom`） |
| `api/database/migrations/system/` には Laravel 標準テーブルだけ | `api/database/migrations/system/0001_01_01_000001_create_laravel_tables.php`（ディレクトリの一覧） |
| DB 規約（置き場所・ENUM・BigInt・日時・コメント・値のケース） | `.claude/database.md` |
| パッケージ化の条件（composer・`PackageLayerTest`） | `.claude/architecture.md` 1・6 節 |
| タイムゾーン UTC、`ClockUtility::nowToString()`・`setNow()` | `api/config/app.php`、`packages/nexus-core/src/Utilities/ClockUtility.php` |
| DB のイメージ | `docker-compose.yml`（`db-system` ほか） |
| 録画用シーダーの方式・マーカー・リセット | `api/database/seeders/Recording/README.md`、`RecordingScenarioSeeder.php`、`Scenarios/RecordingAgreementSeeder.php`・`RecordingResetSeeder.php` |
| 規約の本文の置き場・許可タグ・検査 | `docs/api/guides/terms_html.md`、`api/tests/Feature/Recording/RecordingTermsHtmlTest.php` |
| nginx の静的配信の設定 | `docker/api-nginx/api-nginx.conf` |
| Domain の定数の置き方 | `api/app/Domain/Mailbox/Constants/Category.php` |

**未確認**（確かめる段階）: 使っている MySQL のバージョンと `EXPLAIN`（S3）／`api/public/information/` の実配信（S3）／`master:build` が `sys_*` を配信 SQLite に含めないこと（S3 のレビュー）／login 全体の負荷への影響（S3 の後。測るなら）／パッケージ化した場合のマイグレーションの移し替え（将来）。
