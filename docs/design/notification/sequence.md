# 通知（notification）シーケンス設計（S2）

機能 `notification` のサーバーの通信シーケンス。対象は (1) 通知の作成と配信、(2) 一覧、(3) 1 件の既読、(4) すべて既読、(5) 異常系、(6) トランザクション境界・冪等・排他。**「現行」と「変更後」を分けて書く**（変更後は C1・C2。人が既定案を採用して決めたもの）。

- 要件: `Nexus/docs/requirements/notification.md`（**仕様の正本**）、全体設計: `Nexus/docs/design/notification/overview.md`
- DB: [db.md](db.md)、API: [api.md](api.md)（項目・エラー・変更の根拠。実行結果は api.md 3 節）
- 凡例: 「読んだ」= コードを読んだだけ。「実行」= 一時テストで確かめた（api.md 3 節）。「未確認」= 未実施。サーバーは main `fea4ab9b`。
- Reverb の挙動（接続・ping 間隔・再接続）はこの設計の対象外で、**実機・実行で確かめる**（Q5・Q10。S5）。

## 0. 共通の前提（読んだ）

- 3 API は `maintenance` → `platform` → `master.version` → `auth.token` → `idempotency` → `player.lock` の順（`api/routes/api.php` L87 のグループ）。`player.lock` は同じプレイヤーのリクエストを直列にする（最大 5 秒待ち、取れなければ 409）。
- 書き込み（`read`・`read_all`）は `executeWithTransaction()` の中。`trx_notification` は Model を持たず、Repository が `DB::table` で直接更新する（db.md 1 節）。`updated_resources` は返さない。
- `list` はトランザクションを張らない（読み取りのみ）。
- 冪等ミドルウェアは、同じ `X-Unique-Request-Identifier` の再送に保存済みの応答（2xx）を返し、処理中の重複は 409。ヘッダーが無いと素通し（実行）。

## 1. 通知の作成と配信（実装済み。変更は payload の許可リストだけ）

```mermaid
sequenceDiagram
    autonumber
    participant S as 送り手の UseCase（フレンド・ギルド）
    participant L as NotifyOn* リスナー
    participant Q as キュー（api-queue）
    participant J as SendNotificationJob
    participant F as NotificationPayload（変更後・新規）
    participant N as NotificationService
    participant DB as trx_notification（受け手のシャード）
    participant P as sys_player
    participant R as Reverb

    S->>S: 元の処理（申請・承認など）をコミット
    S-->>L: ドメインイベント（FriendApplySent など）
    L->>Q: SendNotificationJob を積む（afterCommit。変更後: payload に内部のプレイヤー ID を載せない）
    Note over Q: 送り手がロールバックしたジョブは積まれない（テストで確認済み）
    Q->>J: handle()
    J->>F: filter(type, payload)（変更後。許可リストのキーだけ残す）
    F-->>J: payload
    J->>N: notify(受け手, type, title, body, payload)
    N->>DB: INSERT（受け手のシャードへ直接。is_read = 0）
    DB-->>N: id
    Note over N: ReverbNotificationDispatcher->dispatch() を呼ぶ（中身は何もしない）
    N->>P: selectById（受け手の my_id を引く）
    alt my_id が引けない
        Note over N: 保存だけして、ブロードキャストは省く（例外にしない。重複防止）
    else 引けた
        N->>R: NotificationCreated を private-notification.<my_id> へ（notification.created。id・type・title・body・payload・created_at）
    end
```

- 受け手は送り手と別のシャードにいることがある。送り手のトランザクションには含められないので、コミット後のジョブで書く（読んだ。`SendNotificationJob` のコメント）。
- `notify` は INSERT のあと `ReverbNotificationDispatcher::dispatch()` を呼ぶが、中身は空（ブロードキャストは後段の `NotificationCreated`。読んだ）。
- ワーカーが止まっていると通知は作られず、トーストも出ない（要件）。
- ギルド全員宛（`guild_member_joined` / `guild_member_left`）は `SendGuildNotificationJob` → `notifyGuild` → `presence-guild.<guild_id>` へブロードキャストするだけで、**保存しない**。変更後は、ここでも許可リストを通し、payload から内部のプレイヤー ID を落とす（空になる。決定（人。既定案を採用）。api.md 11 節 #1）。
- 注意（未確認）: `notify` は INSERT のあとに my_id の取得とイベント発行をする。その途中で例外が出るとジョブが再試行され、通知が重複しうる。コードのコメントは my_id が引けない場合に限り例外を避けている。再試行の設定・実際の重複は確かめていない（この機能では変えない）。

## 2. 一覧 `list`

### 2.1 現行

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as ListUseCase
    participant S as NotificationService
    participant R as NotificationRepositoryAdapter
    participant DB as trx_notification（本人のシャード）

    C->>U: POST /notification/list (only_unread?)
    Note over U: ListRequest の検証（only_unread が真偽値でなければ 422）
    U->>S: findByPlayer(自分, only_unread)
    S->>R: selectByPlayerId
    R->>DB: WHERE sys_player_id = 自分（AND is_read = 0）ORDER BY id DESC（上限なし）
    U->>S: countUnread(自分)
    S->>R: countUnread
    R->>DB: COUNT(sys_player_id = 自分 AND is_read = 0)
    U-->>C: notification_list（全件。payload は空だと []）・unread_count
```

### 2.2 変更後（C1・C2。S3 で実装）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as ListUseCase
    participant S as NotificationService
    participant R as NotificationRepositoryAdapter
    participant DB as trx_notification（本人のシャード）
    participant F as NotificationPayload
    participant P as ListResponse

    C->>U: POST /notification/list (only_unread?)
    Note over U: 冪等キーは付けない。player.lock は通る
    U->>S: findByPlayer(自分, only_unread, limit = 100)
    S->>R: selectByPlayerId(自分, only_unread, 100)
    R->>DB: WHERE sys_player_id = 自分（only_unread なら AND is_read = 0）ORDER BY id DESC LIMIT 100
    Note over R,DB: 絞り込み → 並べ替え → 上限の順。未読だけの新しい順 100 件（api.md 4.3）
    U->>S: countUnread(自分)
    S->>R: countUnread
    R->>DB: COUNT（上限・only_unread の影響を受けない全体の未読数）
    U->>P: ListResponse(notifications, unread_count)
    P->>F: 各通知の payload を filter(type, payload)（保存済みの内部 ID もここで落ちる）
    F-->>P: 許可リストのキーだけ。空は {}
    U-->>C: notification_list（最大 100 件）・unread_count（全体）
```

- 読み取りの実行計画は、そのプレイヤーの全行を読んで並べ替え、先頭 100 件を取る形（db.md 3 節。索引は足さない）。
- 一覧と未読数は別のクエリ（同じトランザクションではない）。`player.lock` が同じプレイヤーの書き込みと直列にするが、通知の作成ジョブはロックの外なので、2 つのクエリの間に通知が増えると、一覧に無い通知が `unread_count` に入ることがある（次の `list` で揃う）。
- マスター（mst）は引かない。

## 3. 1 件の既読 `read`

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant M as idempotency / player.lock
    participant U as ReadUseCase
    participant S as NotificationService
    participant DB as trx_notification（本人のシャード）

    C->>M: POST /notification/read (trx_notification_id) + X-Unique-Request-Identifier
    alt 同じキーが保存済み
        M-->>C: 保存済みの応答（HIT）
    else 同じキーが処理中
        M-->>C: 409 (40900)
    else 新しいキー（またはキー無し）
        M->>U: handle(自分, trx_notification_id)
        Note over U: executeWithTransaction 開始
        U->>S: markAsRead(id, 自分)
        S->>DB: SELECT（主キー）
        alt 行が無い／他人の通知
            Note over S: 何もしない（エラーにしない）
        else 自分の通知
            S->>DB: UPDATE is_read = 1, read_at = 現在 WHERE id AND is_read = 0
        end
        U->>S: countUnread(自分)
        S->>DB: COUNT
        Note over U: コミット
        U-->>M: unread_count
        M-->>C: 200 {unread_count}（キーがあれば応答を 24 時間保存）
    end
```

- すでに既読なら UPDATE の条件（`is_read = 0`）に当たらず、`read_at` は変わらない（冪等）。
- 他人の通知・存在しない ID の違いを応答で見せない（ID の総当たり対策）。
- `trx_notification_id` が無い・整数でない・1 未満は、`ReadRequest` の検証で 422（UseCase に入らない）。

## 4. すべて既読 `read_all`

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant M as idempotency / player.lock
    participant U as ReadAllUseCase
    participant S as NotificationService
    participant DB as trx_notification（本人のシャード）

    C->>M: POST /notification/read_all + X-Unique-Request-Identifier
    alt 保存済み
        M-->>C: 保存済みの応答（HIT。再送の間に届いた通知は数に入らない）
    else 新しいキー（またはキー無し）
        M->>U: handle(自分)
        Note over U: executeWithTransaction 開始
        U->>S: markAllAsRead(自分)
        S->>DB: UPDATE is_read = 1, read_at = 現在 WHERE sys_player_id = 自分 AND is_read = 0（一覧に出ない未読も対象）
        U->>S: countUnread(自分)
        S->>DB: COUNT
        Note over U: コミット
        U-->>M: unread_count（通常 0）
        M-->>C: 200 {unread_count}
    end
```

- 未読が無くても成功する（UPDATE が 0 行）。
- 通知の作成ジョブは `player.lock` の外なので、処理中に届いた通知は既読にならず、`unread_count` に入ることがある。

## 5. 異常系

| 状況 | 結果 | 備考 |
| --- | --- | --- |
| 認証なし・トークン不正 | 401 | UseCase に入らない（実行） |
| 入力の検証エラー（`only_unread`・`trx_notification_id`） | 422 | Laravel 標準（実行） |
| 同じプレイヤーの別リクエストが処理中で、5 秒待っても取れない | 409（40900） | `player.lock`。再試行してよい |
| 同じ冪等キーが処理中 | 409（40900） | キーを付けた `read`・`read_all` だけ |
| 冪等キーの再送（保存済み） | 保存済みの 200 | `X-Idempotency-Cache: HIT` |
| `read` が他人・存在しない ID | 200・何も変わらない | エラーにしない |
| ロック基盤の不達 | 503（50300） | 共通 |
| メンテナンス中 | 503 | 共通 |
| 保存済みの種別が `NotificationType` に無い | `list` が 500（全体が失敗） | 現行では起きない。変更しない（api.md 9 節・11 節 #3。決定（人）） |
| 通知のジョブが失敗 | キューの再試行（設定は未確認） | 保存を正とする。トーストが出なくても一覧で見られる |
| Reverb が止まっている | トーストが出ない。保存は済む | 一覧は影響を受けない。接続側の挙動は実行で確かめる（S5） |

## 6. トランザクション境界・冪等・排他

| 処理 | トランザクション | 冪等 | 排他 |
| --- | --- | --- | --- |
| 通知の作成（ジョブ） | 送り手のコミット後。ジョブの INSERT は単独（UoW を通さない） | 無い（再試行で重複しうる。1 節の注意） | 無い（`player.lock` の外。受け手のロックを取らない） |
| `list` | なし | キーを付けない（付けると古い応答が 24 時間返る） | `player.lock`（直列。行ロックなし） |
| `read` | `executeWithTransaction`（既読化と未読数の取得が同じ） | 自然に冪等（`is_read = 0` の行だけ更新）。キーを付ける（決定（人。既定案を採用）） | `player.lock` |
| `read_all` | 同上 | 同上 | 同上 |

- `read`・`read_all` は書き込みのあとの `COUNT` を同じトランザクションで読むので、応答の `unread_count` は自分の書き込み後の値。
- 冪等キーのキャッシュは Redis で、`idempotency:{player_id}:{キー}:{path}`、24 時間。2xx だけ保存する（業務エラーが無い API なので、保存される 299 は無い）。
