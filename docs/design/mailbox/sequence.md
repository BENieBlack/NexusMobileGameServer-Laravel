# メールボックス シーケンス設計（S2）

機能 `mailbox` のサーバーの通信シーケンス。対象は (1) 一覧、(2) 既読、(3) 受け取り（正常・異常）、(4) 一括受け取り、(5) ロック、(6) `player.lock` と行ロック（期限切れバッチとの競合。N7）、(7) トランザクション境界・冪等の再実行。**「現行」と「変更後」を分けて書く**（変更後は C1〜C5。仮置き（人の確認待ち）を含む）。

- 要件: `Nexus/docs/requirements/mailbox.md`（**仕様の正本**）、全体設計: `Nexus/docs/design/mailbox/overview.md`
- DB: [db.md](db.md)、API: [api.md](api.md)（項目・エラー・各変更の根拠。実行結果は api.md 3 節）
- 凡例: 「読んだ」= コードを読んだだけ。「実行」= 一時テストで確かめた（api.md 3 節）。「未確認」= 未実施。サーバーは main `6e16e3f5`。

## 0. 共通の前提（読んだ）

- 5 API は `maintenance` → `platform` → `master.version` → `auth.token` → `idempotency` → `player.lock` の順（`api/routes/api.php`）。`player.lock` は同じプレイヤーのリクエストを直列にする（最大 5 秒待ち、取れなければ 409）。
- 書き込みは `executeWithTransaction()` の中で Repository のキューに積み、`flush()`（変わった列だけ UPDATE。PITR ログも同じトランザクション）→ コミットの順。例外が出ればすべてロールバックし、`updated_resources` も捨てる。`updated_resources` はコミット後に Response へ付く。
- `list` はトランザクションを張らない（読み取りのみ）。
- 冪等ミドルウェアは、同じ `X-Unique-Request-Identifier` の再送に保存済みの応答（2xx。業務エラー 299 も）を返し、処理中の重複は 409。

## 1. 一覧（現行のまま。変更は C5 の `amount` だけ）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as ListUseCase
    participant R as TrxMailboxRepository
    participant M as MailboxMessageService
    participant DB as trx / mst

    C->>U: POST /mailbox/list (category?, priority?, only_unread?, only_locked?)
    Note over U: Request の検証（範囲外の category・priority は 422）
    U->>R: selectByPlayerId(自分, 絞り込み)
    R->>DB: category / priority があれば mst_mailbox から該当 ID を先に引く
    R->>DB: trx_mailbox（自分・is_delete=0・期限内）+ mstMailbox・contentCollection・trxPlayer をまとめて読む（メッセージの文言はマスターのキャッシュ `MstMessageRepository` から引く）
    R->>R: 優先度 → 作成日時の新しい順に PHP で並べる
    U->>R: countUnreadByCategory(自分)
    R->>DB: 自分・未削除・期限内・read_at が NULL（絞り込みの影響を受けない）
    U->>M: renderMessages（Accept-Language → 既定言語 → 空文字。テンプレート展開）
    U-->>C: mailbox_list・unread_counts・total_unread（C5: content_list[].amount は付与量）
```

- 書き込み・`updated_resources` なし。冪等キーは付けない。`player.lock` は通る（認証後の POST は全て `auth.token` → `idempotency` → `player.lock` の下。行ロックは使わない）。
- マスター（`mst_mailbox`）が引けないメールは、`category` 等が null・`content_list` が `[]`・`title`/`body` が空文字になる（読んだ。`ListResponse` の `?->`）。
- 0 件のとき `unread_counts` は `[]`（実行で確認。D6）。

## 2. 既読 `open`

### 2.1 現行

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as OpenUseCase
    participant R as TrxMailboxRepository
    participant DB as trx_mailbox

    C->>U: POST /mailbox/open (trx_mailbox_id)
    Note over U: executeWithTransaction 開始
    U->>R: selectById（行ロックなし）
    R->>DB: SELECT（主キー）
    alt 行が無い／他人の行
        U-->>C: MAILBOX_NOT_FOUND (20001)
    else 既読済み
        U-->>C: 成功（何もしない）
    else 未読
        U->>R: markAsOpened（is_opened=1・read_at を初回だけ記録）
        Note over U: flush → コミット
        U-->>C: trx_mailbox_id・is_opened=true
    end
    Note over U,DB: 削除済み・期限切れも通る（削除済みは実行で確認）
```

### 2.2 変更後（C2・N7）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as OpenUseCase
    participant R as TrxMailboxRepository
    participant DB as trx_mailbox

    C->>U: POST /mailbox/open (trx_mailbox_id)
    Note over U: executeWithTransaction 開始
    U->>R: selectByIdForUpdate
    R->>DB: SELECT ... FOR UPDATE（バッチが同じ行を書いていれば、終わるまで待つ）
    alt 行が無い／他人の行／is_delete=1（C2）
        U-->>C: MAILBOX_NOT_FOUND (20001)
    else 既読済み
        U-->>C: 成功（何もしない）
    else 未読
        U->>R: markAsOpened
        Note over U: flush → コミット
        U-->>C: trx_mailbox_id・is_opened=true
    end
```

期限切れ・受け取り済みは通る（既読にできる。要件の表どおり）。

## 3. 単体受け取り `receive`

### 3.1 現行（Q1・Q3・Q4 の再現を含む）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as ReceiveUseCase
    participant R as TrxMailboxRepository
    participant D as ResourceDeliveryService
    participant H as 付与ハンドラ
    participant DB as trx / mst

    C->>U: POST /mailbox/receive (trx_mailbox_id)
    Note over U: executeWithTransaction 開始
    U->>R: selectById（行ロックなし）
    alt 行が無い／他人の行
        U-->>C: MAILBOX_NOT_FOUND
    else 受け取り済み
        U-->>C: MAILBOX_ALREADY_RECEIVED (20002)
    else 受け取れる（期限切れ・削除済みでもここへ来る = Q1・Q3。実行で確認）
        U->>DB: mst_mailbox_content を取得（mstMailbox.contentCollection）
        U->>U: content_type → ResourceType（未知は MASTER_DATA_NOT_FOUND）・量 = content_quantity × amount
        U->>D: addResources → deliver(自分)
        loop 添付ごと
            D->>H: handle（ハンドラ無しの種別は continue で飛ばされ、集計に載らない。2 周目にも警告ログが出る。実害なし）
            H-->>D: 例外 → catch して「配送完了」にする（失敗理由は none のまま = Q4。実行で確認）
        end
        D-->>U: 集計（件数）
        alt 集計の件数が 0
            U-->>C: INTERNAL_ERROR（ロールバック）
        else 0 でない（一部の失敗は見えない）
            U->>R: markAsReceived（is_received=1・received_at）
            Note over U: flush → コミット
            U-->>C: received_content_list（付与しようとしたもの）・updated_resources
        end
    end
```

### 3.2 変更後（C1・C2・C3・N7）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as ReceiveUseCase
    participant R as TrxMailboxRepository
    participant D as ResourceDeliveryService
    participant H as 付与ハンドラ
    participant DB as trx / mst

    C->>U: POST /mailbox/receive (trx_mailbox_id)
    Note over U: executeWithTransaction 開始
    U->>R: selectByIdForUpdate
    R->>DB: SELECT ... FOR UPDATE
    alt 行が無い／他人の行／is_delete=1（C2）
        U-->>C: MAILBOX_NOT_FOUND (20001)
    else 受け取り済み
        U-->>C: MAILBOX_ALREADY_RECEIVED (20002)
    else 期限切れ（expires_at が過去。NULL は無期限）（C1）
        U-->>C: MAILBOX_EXPIRED (20005)（仮置き）
    else 受け取れる
        U->>DB: 添付を取得し ResourceType・付与量に変換（未知は MASTER_DATA_NOT_FOUND。付与量 0 の添付は除く）
        U->>D: ResourceDeliveryContent を自分で作り unique_id を控える → addContents → deliver(自分, 例外を投げ直す指定)（C3）
        loop 添付ごと
            D->>H: handle
            H-->>D: 例外 → 呼び出し元へ（握りつぶさない）
        end
        D-->>U: 集計
        alt ハンドラの例外／控えた unique_id が集計に載っていない（ハンドラ無しの種別。件数ではなく unique_id で照合。連鎖で増えた内容は対象外）
            U-->>C: INTERNAL_ERROR（全体ロールバック。付与も受け取り済みも残らない）
        else 全件成功
            U->>R: markAsReceived
            Note over U: flush → コミット
            U-->>C: received_content_list・updated_resources
        end
    end
```

- 添付なしのメールは付与なしで受け取り済みになる（F8。現行のまま）。
- 判定の順（受け取り済み → 期限切れ）は仮置き（人の確認待ち。api.md U2）。

## 4. 一括受け取り `receive_all`

### 4.1 現行（Q10 の再現）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as ReceiveAllUseCase
    participant R as TrxMailboxRepository
    participant D as ResourceDeliveryService

    C->>U: POST /mailbox/receive_all (trx_mailbox_ids?, category?)
    Note over U: executeWithTransaction 開始
    alt trx_mailbox_ids が無い／空（ID 指定なし）
        U->>R: selectByPlayerId(自分, category)（未削除・期限内）→ 未受け取りだけに絞る
    else ID 指定
        U->>R: 指定 ID ごとに selectById（重複を除かない）→ 自分の行だけ残す（削除済みも残る = Q3）
    end
    alt 対象が 0 件
        U-->>C: MAILBOX_NOT_FOUND（No mailbox to receive）
    end
    loop 対象ごと
        alt 受け取り済み／期限切れ
            U->>U: skipped_count++
        else 添付なし
            U->>R: markAsReceived（ループ内。同じモデルを 2 回目が見て飛ばす）
        else 添付あり
            U->>U: 添付を集約（この時点では受け取り済みにしない）
            Note over U: 同じ ID の 2 回目も未受け取りに見えて集約される（Q10。実行で gold 200 を確認）
        end
    end
    U->>D: addResources → deliver（集約を 1 回）
    D-->>U: 集計（件数 0 のときだけ INTERNAL_ERROR）
    U->>R: 受け取れた ID を markAsReceived（添付ありはここで初めて。添付なしは 2 回目 = D4）
    Note over U: flush → コミット
    U-->>C: received_trx_mailbox_id_list・total_count・skipped_count・updated_resources・（delivery_content_list・delivery_summary）
```

### 4.2 変更後（C2・C3・C4・D4・N7・MB-U1）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as ReceiveAllUseCase
    participant R as TrxMailboxRepository
    participant D as ResourceDeliveryService

    C->>U: POST /mailbox/receive_all (trx_mailbox_ids?, category?)
    Note over U: executeWithTransaction 開始
    alt ID 指定なし
        U->>R: selectByPlayerId(自分, category)（未削除・期限内。行ロックなし）→ 未受け取りだけに絞る
    else ID 指定
        U->>U: ID を重複排除（リクエストでの出現順を保つ。C4）
        loop ID ごと（行ロックは昇順。処理順・応答の並びは出現順）
            U->>R: selectByIdForUpdate（C2・N7）
        end
        U->>U: 他人・存在しない・is_delete=1 を外す（黙って対象外）
    end
    opt ID 指定なし
        U->>D: 添付ごとに受け取れるか判定（canReceive。ハンドラが無い種別・未知の種別を含むメールを外し、外した件数を skipped_count に数える。MB-U1）
    end
    alt 対象が 0 件（ID 指定なしは外した後）
        U-->>C: MAILBOX_NOT_FOUND
    end
    loop 対象ごと
        alt 受け取り済み／期限切れ
            U->>U: skipped_count++
        else 受け取れないメール（ID 指定のとき。ID 指定なしは外し済み）
            U->>U: skipped_count++（受け取り済みにしない。MB-U1）
        else 添付なし
            U->>R: markAsReceived（その場で）
        else 添付あり
            U->>U: 添付を集約し、その場で markAsReceived（C4。ループ後の再実行は廃止）
        end
    end
    U->>D: 添付ごとに ResourceDeliveryContent を作り unique_id を控える（付与量 0 は除く）→ addContents → deliver（集約を 1 回。例外を投げ直す指定。C3）
    alt ハンドラの例外／控えた unique_id が集計に載っていない（件数ではなく unique_id で照合）
        U-->>C: INTERNAL_ERROR（全体ロールバック。ループ内の受け取り済みも残らない）
    else 全件成功
        Note over U: flush → コミット
        U-->>C: received_trx_mailbox_id_list・total_count・skipped_count・updated_resources・（delivery_*）
    end
```

- 受け取り済みの反映をループ内に移しても、付与が失敗すれば例外でトランザクション全体をロールバックするので、「付与されていないのに受け取り済み」は残らない（`flush()` は例外の前に呼ばれない）。
- クライアントは ID 指定なしだけを使う（N5）。ID 指定なしのときの変更は C3 と MB-U1。
- **MB-U1（人の決定 2026-12-04。出典: ユーザー決定）**: 受け取れない種別（`custom`・未知の種別）を含むメールは一括の対象から外す。さもないと C3 の全体失敗で、1 通あるだけで誰の分も受け取れなくなる。判定の方法（`MailboxDeliveryService::canReceive`。ハンドラの有無は配送の仕組みから取る）と `skipped_count` に数えることは AI の仮置き（人の確認待ち）。外したメールは受け取り済みにならない。単体 `receive` は変えない。詳細は [api.md](api.md) の 7.5 節。

## 5. ロック `lock`（現行のまま）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant U as LockUseCase
    participant R as TrxMailboxRepository
    participant DB as trx_mailbox

    C->>U: POST /mailbox/lock (trx_mailbox_id, is_locked)
    Note over U: executeWithTransaction 開始
    U->>R: selectByIdForUpdate
    R->>DB: SELECT ... FOR UPDATE（バッチが同じ行を押さえていれば待つ。最新の is_delete を読む）
    alt 行が無い／他人の行
        U-->>C: MAILBOX_NOT_FOUND
    else is_delete=1
        U-->>C: MAILBOX_ALREADY_DELETED (20004)
    else
        U->>R: toggleProtection（is_protected を更新）
        Note over U: flush → コミット
        U-->>C: trx_mailbox_id・is_locked
    end
```

## 6. `player.lock` と行ロック（FOR UPDATE）・期限切れバッチとの競合（N7）

### 6.1 何が何を守るか

| 仕組み | 守るもの | 守れないもの |
| --- | --- | --- |
| `player.lock` | **同じプレイヤーの API 同士**の直列化（同時の `receive` が二重に付与しない・`receive` と `lock` が混ざらない） | バッチ `mailbox:delete-expired`（`player.lock` を取らない） |
| 行ロック（`FOR UPDATE`） | **API とバッチの競合**。両方が同じ行を押さえてから読み直して判定・更新する | 別の行（バッチは 1 行ずつロックするので、複数行のデッドロックは起きない） |
| 更新が「変わった列だけ」 | `receive` の `is_received` と バッチの `is_delete` が互いを巻き戻さない | 判定そのもの（古い値で判定すると、削除済みを受け取れてしまう） |

### 6.2 競合の例と変更後の結果（`receive` とバッチ）

```mermaid
sequenceDiagram
    autonumber
    participant API as receive（player.lock の中）
    participant DB as trx_mailbox の 1 行
    participant B as バッチ（player.lock の外）

    Note over API,B: 変更後（N7: receive も FOR UPDATE で読む）
    B->>DB: BEGIN → SELECT ... FOR UPDATE（期限切れ・非保護・未削除を再判定）
    API->>DB: BEGIN → SELECT ... FOR UPDATE（待つ）
    B->>DB: is_delete=1 → COMMIT
    DB-->>API: ロックが外れ、最新の行（is_delete=1）を読む
    API-->>API: C2 の判定 → MAILBOX_NOT_FOUND（付与しない）
```

| ケース | 現行 | 変更後 |
| --- | --- | --- |
| バッチが先に `is_delete = 1` を書き、その後 `receive` | 行ロックが無く検査も無いので、**削除済みでも受け取れる**（実行で確認。`receive` は `is_delete` を見ない） | 検査があり NOT_FOUND |
| `receive` が行を読んだ後に、バッチが `is_delete = 1` を書き、その後 `receive` が書く | 古い値で判定して通る。更新は `is_received`・`received_at` だけなので `is_delete` は巻き戻らない（読んだ）。結果は「削除済みかつ受け取り済み」 | `FOR UPDATE` で、後から来た側が待つ。`receive` が先なら付与してコミット → バッチは再判定（`isDeletable` は `is_received` を見ない）して削除（受け取り済みのメールが消えるのは仕様どおり）。バッチが先なら上の図 |
| `lock` とバッチ | 両方が `FOR UPDATE`。先に保護された行はバッチの再判定で除外される（`MailboxRowLockTest` で確認済み。実行はこのテストの存在を読んだだけで、今回再実行はしていない） | 変更なし |
| 期限切れ（バッチ前）の `receive` | 通る（Q1。実行で確認） | 行ロックで読んだ最新値で `isExpired()`（一覧の SQL も `>=` に揃えて境界を統一。api.md 6.3.1）を判定し MAILBOX_EXPIRED（C1）。バッチの有無に依らず拒否する |

`FOR UPDATE` はトランザクションの中でだけ使える（`selectForUpdate` が外では `LogicException`）。`open`・`receive`・`receive_all` はいずれも `executeWithTransaction` の中で呼ぶので満たす。`selectByIdForUpdate` は、リクエストスコープのキャッシュにある同じ行を最新の値で差し替える（古い値のまま書いて他方の更新を巻き戻さないため）。

**方針（仮置き（人の確認待ち））**: N7 の既定案どおり `open`・`receive`・`receive_all`（ID 指定）も `FOR UPDATE`。`receive_all`（ID 指定なし）は、期限内の行だけを読み、バッチが書く行（期限切れ）と重ならないため、ロックしない（境界の 1 秒の窓があっても、双方が別の列だけを書くので巻き戻らない。db.md 4 節）。この競合は**同時実行そのものを実行では再現していない**（未確認。S3 で `MailboxRowLockTest` の方式を `receive`・`open` に広げて確かめる）。

## 7. トランザクション境界・冪等の再実行

| 項目 | 内容 |
| --- | --- |
| 境界 | `open`・`receive`・`receive_all`・`lock` は `executeWithTransaction` の 1 トランザクション（sys + 全シャード + log の接続を同時に開始し、同時にコミット）。`list` はトランザクションなし |
| 失敗時 | 例外ですべてロールバック（付与・受け取り済みの更新・PITR ログ）。`updated_resources` も返さない。業務エラー（299）も同様 |
| `receive` 成功後の再送（同じ冪等キー） | 保存済みの応答（同じ `received_content_list`・`updated_resources`）が返る。再付与されない |
| `receive` 成功後の再実行（別の冪等キー） | MAILBOX_ALREADY_RECEIVED（20002） |
| `receive` 失敗（業務エラー 299）の再送（同じキー） | 同じエラーが返る（299 も 24 時間保存。`.claude/api.md`）。条件が変わっても（例: 期限が延びた）同じ結果なので、再試行は新しいキーで行うが、クライアントは 299 の再試行を前提にしない（業務エラーは原則再試行しても変わらない）。5xx・通信断・409 は同じキーで再試行 |
| 処理中の重複（同じキー） | 409（40900）。`player.lock` が取れないときも 409 |
| `receive_all`（ID 指定なし）の再実行 | 成功後の別キー: 未受け取りが無ければ MAILBOX_NOT_FOUND。同じキーの再送は保存済みの応答 |
| `open`・`lock` の再実行 | 同じ内容なら結果は変わらない（冪等）。別キーでも成功する |
| 同時の `receive`（同じメール・別キー） | `player.lock` で直列化。後続は ALREADY_RECEIVED |
| 他人のメール | `open`・`receive`・`lock` は MAILBOX_NOT_FOUND。`receive_all`（ID 指定）は黙って対象外（全部他人なら NOT_FOUND）。他人のメールの存在は区別して教えない |
| シャード | 認証したプレイヤーのシャードだけを読み書きする。`trx_mailbox_id` はシャード内でだけ一意（db.md 4 節）で、所有者検査（`sys_player_id`）で守る。シャードをまたぐ処理は API に無い（バッチだけが全シャードを走査） |

## 8. 期限切れバッチ（参考。変更なし）

```mermaid
sequenceDiagram
    autonumber
    participant S as スケジュール（毎日 03:00）
    participant B as mailbox:delete-expired
    participant DB as 各シャードの trx_mailbox

    S->>B: 実行（--limit 既定 1000。全シャード合計）
    loop シャード
        B->>DB: 候補を読む（is_delete=0・is_protected=0・expires_at が過去。ロックなし）
        loop 候補の 1 行
            B->>DB: トランザクション → FOR UPDATE で読み直し → 再判定（保護・削除済み・期限）
            B->>DB: 対象なら is_delete=1（論理削除）→ コミット
        end
    end
```

物理削除はしない。ロック中（`is_protected`）のメールは対象外。バッチの 1,000 件の上限・実行結果そのものは今回は実行していない（読んだ。テストは `DeleteExpiredMailboxCommandTest`・`MailboxRowLockTest` が既にある）。
