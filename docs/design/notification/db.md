# 通知（notification）DB 設計（S2）

機能 `notification` のサーバー側 DB 設計。**実装済みの機能**なので、実装（マイグレーション・Repository・Adapter）が正で、ここにはコードを読んで、または実行して確かめた事実と、今回の変更に伴う DB の扱いを書く。確かめていないものは「未確認」と書く。

- 要件: `Nexus/docs/requirements/notification.md`（**仕様の正本**。F / Q の節記号で指す）、全体設計: `Nexus/docs/design/notification/overview.md`（マージ済み。C1〜C6・N1〜N8・Q1〜Q10 はそこと台帳の記号）、台帳: `Nexus/docs/progress/notification/progress.md`
- API: [api.md](api.md)、シーケンス: [sequence.md](sequence.md)
- DB 全般の規約: `.claude/database.md`
- 凡例: 「読んだ」= コードを読んだだけ。「実行」= テスト用 DB に対する一時的な確認（確認後に削除済みで、リポジトリには残していない）。「未確認」= どちらもしていない。「決定（人）」= 人が回答した（人が既定案を採用したものを含む。2026-12-06）。「仮置き」= AI が既定案で決めたまま、人の回答が無いもの（ページング・保持日数・削除〔台帳 N7〕と、新しいクラス名・定数名だけ）。サーバーは main `fea4ab9b` 時点。

## 1. 結論

| 項目 | 内容 |
| --- | --- |
| **スキーマ変更** | **なし**。`list` の上限 100 件（C1）は読み出しの `LIMIT` だけ、payload の内部 ID（C2）は JSON の中身の扱いだけで、列・索引・テーブルは増減しない。マイグレーションは追加しない（2・3 節） |
| 関係するテーブル | trx: `trx_notification`（シャード）1 つだけ。sys・mst・log のテーブルは持たない |
| シャード方針 | 受け手のプレイヤーのシャードに保存する。送り手と別のシャードのことがある。書き込みはコミット後のキューのジョブ。`read`・`read_all`・`list` は本人のシャード（4 節） |
| マスターデータ | 関係しない。種別・絵文字はコード側の定義。クライアントが通知のためにマスターを引くことも無い（5 節） |
| 既存の通知データ（payload） | **移行しない。読み出し時に落とす**（6 節）。保存済みの行は書き換えない |
| 索引 | 足さない（3 節。実行計画を一時テーブルで確かめた結果と理由） |
| 保持期間・削除 | 決まっていない（台帳 N7。**削除もページングも入れない**＝仮置き）。行は残り続け、`list` が 100 件で打ち切るだけ（7 節） |
| 録画用シーダー | 作る（S3）。入れるものは 8 節 |
| ER 図 | 9 節 |

### 規約との差（実装の事実。変更しない）

| 規約（`.claude/database.md` ほか） | 実装 |
| --- | --- |
| trx・log に ENUM を使わない | 守っている。`type` は `string`（`varchar(255)`）で、値は PHP の enum `NexusNotification\Constants\NotificationType`（16 種）。DB は値を検査しない |
| 外部キー制約を張らない | 張っていない（`sys_player_id` は数値の参照のみ） |
| 日時は `dateTime`、`timestamps()` を使わない | 守っている（`created_at` / `updated_at` は `dateTime`） |
| trx のテーブルは Model を持つ | **持たない**。`trx_notification` に対応する Model は無く、Repository（`App\Repositories\Shard\NotificationRepositoryAdapter`）が `DB::table('trx_notification')` で直接読み書きし、行は `App\Adapters\Notification\NotificationAdapter` が DTO に変換する（読んだ。クラスのコメントに理由がある。`QueryManager` を通らないので、PITR の変更履歴 `log_change_trx` に載るかは**未確認**。この機能では変えない） |
| テーブルは機能のパッケージのマイグレーションに書く | 守っている（`packages/nexus-notification/database/migrations/shard/`） |
| trx の主キー | `id` は AUTO_INCREMENT（**シャード内でだけ一意**。別シャードに同じ値の行がありうる。`read` は本人のシャード＋所有者の検査があるので実害は無い。4 節） |

## 2. 現行のテーブル定義（マイグレーションで確認。読んだ）

マイグレーション: `packages/nexus-notification/database/migrations/shard/2026_01_01_000001_create_notification_tables.php`（1 ファイル・`trx_notification` だけ。`php artisan shard:migrate` で全シャードへ）。

### 2.1 `trx_notification`（trx。受け手のプレイヤーのシャード）

| 列 | 型 | null | 既定 | 説明 |
| --- | --- | --- | --- | --- |
| id | bigint unsigned（AUTO_INCREMENT） | 不可 | - | 主キー。API の `trx_notification_id`。ブロードキャストの `id` も同じ値 |
| sys_player_id | bigint unsigned | 不可 | - | 受け手（シャードキー）。API では返さない |
| type | varchar(255) | 不可 | - | 通知種別（`NotificationType` の値。例: `friend_apply_received`） |
| title | varchar(255) | 不可 | - | タイトル。**作成時の日本語の文面を保存**（C4。多言語化しない） |
| body | text | 不可 | - | 本文（同上） |
| payload | json | **可** | NULL | 種別ごとの追加データ。書き込み側は空の配列のとき NULL を入れる（`NotificationRepositoryAdapter::insert`）。内容は 6 節 |
| is_read | tinyint(1) | 不可 | 0 | 既読フラグ |
| read_at | datetime | 可 | NULL | 既読日時（初めて既読にしたときに記録。UTC） |
| created_at | datetime | 不可 | 現在時刻 | 作成日時（アプリが `ClockUtility::nowToString()` で入れる。UTC） |
| updated_at | datetime | 不可 | 現在時刻 | `ON UPDATE CURRENT_TIMESTAMP` |

索引（実 DB でも確認。3 節の実行）: 主キー `id`、`(sys_player_id, is_read, created_at)`、`(sys_player_id, type)`。

## 3. 索引と読み取りの使われ方（実行で確かめた）

読み取りの形（読んだ。`NotificationRepositoryAdapter`）:

| 用途 | 条件 | 並び |
| --- | --- | --- |
| 一覧 | `sys_player_id = ?`（`only_unread` なら `AND is_read = 0`） | `ORDER BY id DESC`（**変更後は `LIMIT 100` が付く**。api.md 4 節） |
| 未読数 | `sys_player_id = ?` AND `is_read = 0` の `COUNT(*)` | - |
| 既読（1 件） | `id = ?`（主キー）。所有者はアプリ側で確認 | - |
| 全件既読 | `sys_player_id = ?` AND `is_read = 0` の UPDATE | - |

テスト用シャード DB に一時テーブル（`trx_notification` と同じ定義。1 万行・3 人・未読 2 割）を作って `EXPLAIN` を実行した（確認後に削除）。

| クエリ | 実行計画（要点） |
| --- | --- |
| 未読数 | `(sys_player_id, is_read, created_at)` の **covering index lookup**（テーブルを読まない）。足りている |
| 一覧（全部・未読のみ） | 同じ索引で `sys_player_id`（と `is_read`）の範囲を引いたあと、**`Sort: id DESC, limit input to 100 row(s)`**。つまり**そのプレイヤーの行をすべて読んで並べ替え、先頭 100 件を取る**。`LIMIT 100` を付けても読む行数は減らない |
| 一覧（`(sys_player_id, id)` と `(sys_player_id, is_read, id)` を足し、`FORCE INDEX` した場合） | 逆向きの索引走査で並べ替えが無くなる（`Index lookup ... (reverse)`）。ただし**索引を足しただけではオプティマイザは選ばず**、元の索引＋ Sort のままだった（この件数では。ヒントが要る） |

結論（決定（人。既定案を採用）: 索引は足さない）:

- **索引は足さない**。理由: (1) 1 人あたりの通知数が小さい前提では、並べ替えのコストは小さい。(2) 足してもヒント無しでは使われず、効果を確かめられていない。(3) 通知は削除されず増え続ける（7 節）ので、1 人あたりの件数が千件単位になる運用になったら、削除・保持期間（台帳 N7）とあわせて索引を見直す。そのときは `(sys_player_id, id)` を足して `ORDER BY id DESC LIMIT 100` を索引で満たす形を第一候補にする。
- 1 人あたりの通知数の実際の分布・本番相当の件数での計画は**未確認**（開発環境の 1 万行の一時テーブルでの結果。S3 では索引を足さないので確かめる場面は無い）。

## 4. シャード方針

| 事項 | 内容（読んだ） |
| --- | --- |
| 書き込み先 | `insert()`・`markAllAsRead()`・`countUnread()`・`selectByPlayerId()` は、**引数のプレイヤーの割り当てシャード**（`ApiSession::resolveConnectionNameForPlayer`）。通知は別のプレイヤー（フレンド申請の相手など）へ送るため、ログイン中のプレイヤーのシャードへ書くと受け手の一覧に出ない |
| 本人の操作 | `selectById()`・`markAsRead()` は、ログイン中のプレイヤーのシャード（`ApiSession::resolveConnectionName('shard')`）。本人の操作なので、本人のシャードに自分宛の通知がある |
| シャードをまたぐ処理 | `list`・`read`・`read_all` には無い。通知の作成は、送り手のコミット後に別のジョブで受け手のシャードへ書く（送り手のトランザクションに含めない。sequence.md 1 節） |
| `id` のシャード内一意 | 他人のシャードの同じ `id` を `read` に渡しても、本人のシャードを引くだけなので、他人の通知は触れない。本人のシャードに同じ `id` が無ければ何も起きない |
| TiDB への変換 | `packages/nexus-tidb` の変換マイグレーションは `*_id` の命名規約で UUID 化の対象を見つける。`trx_notification` の `id`・`sys_player_id` は対象になりうる。この機能の変更では触れない（**未確認**） |

## 5. マスターデータ

関係しない。通知にマスターは使わない（overview 7 節）。種別（`NotificationType`）はコード側の定義で、`mst_%` のテーブルを持たないので、配信 SQLite にも載らない。クライアントの絵文字の対応表（`toast.gd`）もクライアント側の定義。

## 6. payload の扱い（C2 の決定を受けた設計）

`payload` は種別ごとの追加データ（JSON の連想配列）。現行は、内部のプレイヤー ID（`sys_player_id` の値）を含む種別がある（要件 Q9）。**クライアントは payload をどこでも読んでいない**（クライアントの `.gd` を `payload` で検索してヒット無し。読んだ。トーストも `title`・`body`・`type` だけを使う）。通知を押しても遷移しない（C3）。したがって**公開 ID（`my_id`）へ揃えるのではなく、内部のプレイヤー ID を載せない**。人の決定（C2）は「公開 ID に揃えるか、載せない」で、「載せない」の側を選ぶことは、人が既定案を採用して決定した（2026-12-06。api.md 11 節 #6）。種別ごとの割り当ても同じ決定の範囲。

### 6.1 種別ごとの payload（変更後）

保存・返却・ブロードキャストの 3 つで、同じ許可リスト（キーの allowlist）に揃える。

| 種別 | 現行の項目 | 変更後の項目 | 落とすもの・理由 |
| --- | --- | --- | --- |
| `friend_apply_received` | `sys_friend_apply_id`、`sender_sys_player_id` | `sys_friend_apply_id` | `sender_sys_player_id`（内部のプレイヤー ID。クライアントは使わない） |
| `friend_apply_accepted` | `sys_friend_apply_id`、`receiver_sys_player_id` | `sys_friend_apply_id` | `receiver_sys_player_id`（同上） |
| `guild_apply_received` | `sys_guild_apply_id`、`sys_guild_id`、`applicant_sys_player_id` | `sys_guild_apply_id`、`sys_guild_id` | `applicant_sys_player_id`（同上） |
| `guild_apply_accepted` | `sys_guild_apply_id`、`sys_guild_id` | 同じ | なし |
| `guild_apply_rejected` | `sys_guild_apply_id`、`sys_guild_id` | 同じ | なし |
| `guild_member_joined`（全員宛・保存しない） | `sys_player_id` | なし（空） | `sys_player_id`（加入した人の内部 ID）。**ギルド全員宛は対象外だが、payload の内部 ID は C2 の対象なので、載せないところだけ直す**（決定（人。既定案を採用）。api.md 11 節 #1） |
| `guild_member_left`（全員宛・保存しない） | `sys_player_id` | なし（空） | 同上 |
| 上記以外（発行元なしの 9 種） | （発行されない） | なし（空） | 許可リストに無い種別は空にする。将来の機能が種別を発行するときは、**許可リストに項目を足す**（足さないと落ちる。安全側の既定） |

- `sys_friend_apply_id`・`sys_guild_apply_id`・`sys_guild_id` は、他の API（`friend/apply/list`・`friend/apply/accept`・`guild/detail` など）がすでにクライアントへ返している ID で、内部のプレイヤー ID ではない。クライアントは使わず、C3 は「遷移しない」なので、遷移のためには残さない。**他の API がすでに返している ID で、露出が増えないので残す**（決定（人。既定案を採用）。api.md 11 節 #7）。
- `my_id` へ揃える案を採らない理由: 通知の作成時に `my_id` を引くにはイベントに `my_id` を載せるか、ジョブで `sys_player` を引く必要がある（通知を発行する側の機能の変更になる。対象外）。クライアントが使わない項目のために足さない。必要になった機能が、そのときに `*_my_id` を許可リストに足す。

### 6.2 既存の通知データ（保存済みの payload）

選択肢と決定:

| 案 | 内容 | 判断 |
| --- | --- | --- |
| A. 移行する | 全シャードの `trx_notification` を走査し、`JSON_REMOVE` で内部 ID のキーを消す | 採らない。全シャード・全行の一括更新で、失敗時の戻しが無い（消した値は戻せない）。運営の都合で全員の `updated_at` が変わる。クライアントに出さなければ実害が無い |
| **B. 読み出し時に落とす** | **`list` の応答を作るとき、種別ごとの許可リスト（6.1）に無いキーを捨てる** | **採る（決定（人。既定案を採用））**。保存済みの行は書き換えない。DB に内部 ID は残るが、API・ブロードキャストには出ない。実装は S3（`NotificationPayload` に許可リストを持たせ、`ListResponse` と、書き込み側のジョブで使う。api.md 8 節） |

- 書き込み側にも同じ許可リストを通す（`SendNotificationJob`）。理由: デプロイの切り替わりの時点でキューに残っている旧コードのジョブ（旧リスナーが内部 ID を載せたもの）が、新コードで実行されたときに保存・ブロードキャストへ出てしまうのを防ぐ。
- 将来、消したくなったときの手順（今回は作らない）: 全シャードを `shard:migrate` ではなく、バッチ（artisan コマンド）で、`type` ごとに `JSON_REMOVE` する。実施するときは別の機能として設計する。

### 6.3 payload の JSON の形

- 保存: 空のときは NULL（現行どおり）。キーは 6.1 のとおり。値は整数。
- 返却: `payload` は**常にオブジェクト**（空のときは `{}`）。現行は空だと PHP の空配列が JSON の `[]` になる（一時テストで確認。api.md 3 節）。クライアントの一覧はまだ無いので、いま直せば互換の問題は無い（api.md 8 節の変更）。
- ブロードキャスト（`notification.created`）の `payload` は、空のとき `[]` のまま（クライアントのトーストは payload を読まないので影響が無い。この機能では直さない）。

## 7. 件数・保持期間・負荷

- **削除の仕組みは無い**（読んだ。`trx_notification` を削除するコードは見つからない。既読・未読とも残る）。保持日数・削除・ページングは人の回答が無く、台帳 N7 で**未決**。上限 100 件の下では、**ページングなし・削除なし**で進める（**仮置き**。人の回答なし。overview 8 節 N7）。
- `list` の 100 件は**読み出しの打ち切りだけ**で、行は消えない。100 件を超える古い通知は、一覧に出ないが DB に残る（`unread_count` には数えられる。未読が 100 件を超えていると、一覧に出ない未読がある。`read_all` は見えていない分も既読にする。api.md 4 節）。
- 1 人あたりの件数が増えると、`list` は 3 節のとおりそのプレイヤーの全行を読んで並べ替える。件数が千件単位になったら、削除（保持期間）と索引を一緒に決める（N7）。

## 8. 録画用シーダー（S3 で作る。決定（人。既定案を採用））

画面（通知一覧）があり S5 で動画を撮るため、確認用の通知を入れるシーダーを足す。方式は既存の録画用シーダー（`api/database/seeders/Recording/README.md`。`RecordingMailboxSeeder` と同じ形）。**ここには入れるものだけを決める**。作るのは S3。

- クラス: `Database\Seeders\Recording\Scenarios\RecordingNotificationSeeder`（`RecordingScenarioSeeder` を継承。環境ガード・冪等・マーカー付きの行だけを触る）。`RecordingResetSeeder` に、マーカー付きの `trx_notification` の行の削除（全シャード）を足し、`README.md` のシナリオ一覧も直す。
- 受け手: **`RECORDING_PLAYER_MY_ID` で指した既存の 1 人**（メールボックスの録画用シーダーと同じ。環境変数が無いと何もしない）。通知はプレイヤーのシャードにあるので、そのプレイヤーの割り当てシャードへ書く。
- マーカー: `title` が `[REC]` で始まる行だけを、冪等（`title` をキーに入れ直す）と削除の対象にする。
- 入れるもの（`type` は実際に発行される個人宛の 5 種。`payload` は 6.1 の許可リストの形）:
  - 未読 3 件・既読 2 件（5 種を 1 件ずつ。新しい順の並びと未読の印を見せる）
  - 長い本文 1 件（改行・折り返しの確認。既読として入れる。合計 6 件で、未読 3・既読 3）
  - 未知の種別の行は**入れない**（現行は `list` が 500 になるため。api.md 3 節。クライアントの「未知の種別は既定のベル」はクライアントのテストで見る）
  - **105 件のセット**は別シナリオ（`RecordingNotificationManySeeder`。**既定に入れない**）: 100 件の上限と「古い通知は出ない」の確認用。未読 105 件（`unread_count` が 105 になり、一覧は 100 件になる）
- **既定（`make seed-recording`）には入れない**（決定（人。既定案を採用））。理由: ホームの未読バッジに影響し、他の撮影の画面が変わるため（お知らせ・メールボックスと同じ扱い）。`make seed-recording-one SEEDER=RecordingNotificationSeeder` で流す。
- 0 件の空表示は、`seed-recording-reset` の後（または別のプレイヤー）で撮る。

## 9. ER 図

```mermaid
erDiagram
    sys_player ||--o{ trx_notification : "受け手（sys_player_id。外部キーなし）"

    sys_player {
        bigint id PK
        string my_id "公開 ID。チャンネル名に使う"
    }

    trx_notification {
        bigint id PK "シャード内で一意。AUTO_INCREMENT"
        bigint sys_player_id "受け手。シャードキー"
        string type "NotificationType の値"
        string title "日本語の文面（保存）"
        text body
        json payload "NULL 可。種別ごとの許可リストのキーだけ"
        boolean is_read
        datetime read_at "NULL 可"
        datetime created_at
        datetime updated_at
    }
```

- `sys_player`（sys DB）と `trx_notification`（trx のシャード）は別の DB で、外部キーも JOIN も無い。`sys_player.my_id` は、ブロードキャストのチャンネル名（`private-notification.<my_id>`）を決めるときにだけ引く（`NotificationService::notify`）。
- ギルド全員宛の通知（`guild_member_joined` / `guild_member_left` / `guild_level_up`）は DB に保存しないので、図に無い。

## 10. マイグレーション方針

- **追加なし・既存ファイルの書き換えなし**。
- 将来、索引を足すときは新しいファイル（`2026_MM_DD_HHMMSS_add_xxx_to_trx_notification.php`）で足す（`.claude/database.md` の凍結後の規約。共有の検証環境が無ければ書き換えもできるが、この機能では勧めない）。
