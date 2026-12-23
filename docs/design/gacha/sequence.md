# ガチャ シーケンス

既存実装（`POST /api/gacha/draw`）と、追加する `login` の応答の `trx_gacha_list` のシーケンス。実装が正（draw は現行のコードを読んだ内容。login の追加は設計）。全体設計は Nexus の `docs/design/gacha/overview.md`、要件は Nexus の `docs/requirements/gacha.md`（G-F1〜G-F9 などの ID で指す）。

同じ層の [api.md](api.md)・[db.md](db.md) と同時に書いている。**項目・エラーコード・テーブルの内容が食い違うときは api.md を正とする**（この文書は処理の順序・トランザクション境界・ロックの範囲を書く）。

凡例:
- 「読んだ」: ソースを読んで確かめた。実行はしていない。
- 「未確認」: 読んでいない、または読んでも確定できない。実行して確かめたものは無い。この文書の内容は、すべて読んだ範囲か設計で、動作の実行結果は含まない。

共通の前提（読んだ）:
- `executeWithTransaction` は、BEGIN の対象を system ＋ 自分のシャード（＋宣言した接続）に絞る（TiDB のときだけ system と全シャード）。
- 冪等・プレイヤーロックは Redis（Cache）。DB テーブルではない。
- `CheckMasterHash` は図では省略する。

## 1. 正常系: POST /api/gacha/draw

ルートは `auth.token` → `idempotency` → `player.lock` のグループの中にある（読んだ。`api/routes/api.php`）。冪等キーは `X-Unique-Request-Identifier`。

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant S as サーバー
    participant MST as master DB（自分の版）
    participant SYS as system DB
    participant TRX as シャード（trx_* と log_*）
    participant R as Redis

    C->>S: POST /api/gacha/draw（Bearer, X-Unique-Request-Identifier,<br/>mst_gacha_id, draw_count, selected_candidate_id 任意）
    S->>S: auth.token（プレイヤー特定）
    S->>R: 冪等キー（プレイヤー+キー+パス）を確認。無ければ処理中の印を付ける（5 分）
    S->>R: プレイヤーロック player_request:{id} を取得（30 秒。待ち 5 秒）
    Note over S: ここまでの Redis の操作はトランザクションの外

    Note over S,MST: トランザクションの外（BEGIN 前）の検証
    S->>MST: 読む: mst_gacha（存在・is_active）→ GACHA_NOT_FOUND / GACHA_INACTIVE
    S->>MST: 読む: イベント期間（EventPeriodResolver）, mst_gacha.start_at / end_at
    Note over S: 期間外なら GACHA_NOT_AVAILABLE（時刻は ClockUtility）
    S->>MST: 読む: mst_gacha_cost（mst_gacha_id と draw_count）→ 無ければ GACHA_COST_NOT_FOUND
    S->>SYS: 読む: sys_player.last_login_at
    S->>S: 日跨ぎの判定: last_login_at が calcGameDayStart()（今日の区切り）より前なら DAY_CHANGED（1700）

    rect rgb(235, 245, 255)
    Note over S,TRX: executeWithTransaction 開始（BEGIN: system → 自分のシャード の順）
    S->>TRX: 読む: trx_gacha（プレイヤー+ガチャの進行状況）。無ければ INSERT（current_step=1, daily_draw_count=0）
    Note over S: checkAndResetDaily: daily_reset_at が calcGameDayStart（DAY_START_TIME）より前なら<br/>日次の回数を 0 にして daily_reset_at=now（メモリ上。保存は手順 9 の persist）
    S->>S: 日次の上限の検証（daily_limit > 0 かつ回数 >= 上限 → GACHA_DAILY_LIMIT_EXCEEDED）
    S->>TRX: 読む: 所持（ダイヤ or アイテム）。不足なら例外（ダイヤ不足 / アイテム不足）
    S->>TRX: 書く（キュー）: trx_diamond or trx_item の消費
    S->>MST: 読む: 排出率・景品・ステップ・ステップボーナス（mst_gacha_*）
    Note over S: 抽選（ステップのボーナス位置は選択型・ランダム・通常。メモリ上）
    S->>TRX: 書く（キュー）: 景品の付与先 trx_item / trx_unit / trx_equipment（ResourceDeliveryService）
    S->>MST: 読む: 次のステップの有無・ループ開始のステップ
    S->>TRX: 書く（キュー）: trx_gacha（日次回数+1、通算+draw_count、current_step、リセット時刻）
    S->>TRX: 書く（キュー）: log_action_gacha_draw（unique_request_id, 消費, 景品）
    Note over S,TRX: コールバック終了 → flush（キューの書き込みを実行）→ execAllLogs（log_* を同じトランザクションで）
    Note over S,TRX: COMMIT（BEGIN した順: system → 自分のシャード）。COMMIT 前の失敗は全接続を ROLLBACK。COMMIT 途中の失敗は全接続の原子性の対象外（先に確定した接続は戻らない）
    end
    S->>S: 変更した trx を updated_resources にして Response に付ける
    S->>R: 2xx の応答を gzip で保存（既定 24 時間）→ ロック解放
    S-->>C: 200 prize_list, current_step, daily_draw_count, total_draw_count,<br/>has_next_step, next_step_info, trx_gacha（daily_last_reset_at を含む。updated_resources の外）, updated_resources
```

注記:
- 図の「書く（キュー）」は、Repository の `setModel()` で QueryManager に積まれ、コールバック終了後の `flush()` で初めて SQL になる（読んだ）。`flush()` の後に `execAllLogs()`、その後にコミット（読んだ）。
- このトランザクションで **system DB に書く行は無い**（読んだ範囲。draw の書き込みはシャードの trx と log のみ）。それでも BEGIN と COMMIT は system を含む（絞った集合の先頭が system のため）。
- 日次リセットは、ログインボーナスと同じ `DAY_START_TIME` の区切りで判定する（読んだ。`GachaProgressService::checkAndResetDaily`。Nexus の全体設計では、サーバー PR #228 で揃えたと記録されている）。
- 応答の `total_draw_count`: **現行の値は、`updateProgress` の加算の後に、応答がさらに `+ drawCount` するので、DB より `drawCount` 多い**（読んだ。10 連では 10 多い）。契約は『DB の値と一致する』（api.md 8 節 C7。累計を含む design-change）。
- 応答の `daily_draw_count`: **現行の値は、リセット済みの回数に 1 を足し、さらに `updateProgress` の +1 が効いて、DB より 1 多い**（読んだ。`GachaProgressService::updateProgress` の +1 と、`DrawUseCase` の応答の +1 の二重。c → 応答 c+2、DB c+1）。**契約は『DB の値と一致する』**（api.md 2 節・8 節 C7）。S3 で加算を 1 か所にする。この図の応答は契約どおりに書いている（S3 の前は現行と食い違う）。
- 手順の順序は `DrawUseCase::handle` の 1〜10 に一致する: 検証 → 進行状況の取得とリセット → 日次上限 → 消費 → 抽選 → 付与 → 次のステップ → 進行の更新 → 履歴 → 応答。

## 2. 異常系

### 2.1 期間外・日跨ぎ・日次の上限・消費の不足・候補の未指定

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant S as サーバー
    participant TRX as シャード
    participant R as Redis

    C->>S: POST /api/gacha/draw
    S->>R: 冪等の印 → プレイヤーロック
    alt 期間外（BEGIN の前）
        S-->>C: 299 GACHA_NOT_AVAILABLE（19003）。トランザクションなし・書き込みなし
    else 日跨ぎ（BEGIN の前。下の 2.2）
        S-->>C: 299 DAY_CHANGED（1700）。トランザクションなし・書き込みなし
    else 日次の上限（BEGIN の後）
        S->>TRX: 読む: trx_gacha（無ければキューに INSERT）
        Note over S,TRX: 例外 → ROLLBACK（INSERT はキューのまま実行されず捨てられる）
        S-->>C: 299 GACHA_DAILY_LIMIT_EXCEEDED（19004）
    else 消費の不足（BEGIN の後、消費の前）
        S->>TRX: 読む: 所持
        Note over S,TRX: 例外 → ROLLBACK（消費も進行も残らない）
        S-->>C: 299（ダイヤ不足 or アイテム不足。コードは api.md を正とする）
    else 確定枠の候補の未指定（抽選の中）
        Note over S,TRX: 消費は QueryManager に積んだだけで、flush 前に例外 → ROLLBACK
        S-->>C: 299 GACHA_CANDIDATE_REQUIRED（19008）（S3 で出すようにした後。現行は出ない。下の注記）
    end
    S->>R: 業務エラー（299）の応答も保存される（下の注記）→ ロック解放
```

注記:
- 期間外・ガチャが無い・無効・消費の定義が無いは、BEGIN の**前**に判定する（読んだ）。その時点では書き込みも進行状況の INSERT も起きない。
- 日次の上限・消費の不足・抽選の失敗は、BEGIN の**後**の例外で、`runTransaction` の catch が全接続を ROLLBACK し、`updated_resources` を捨てる（読んだ）。
- **候補の未指定（GACHA_CANDIDATE_REQUIRED）**: 読んだのは、選択型の抽選が候補 ID なしで `GachaDrawException`（`CODE_MISSING_CANDIDATE_ID` = 1001）を投げるところまで。この例外を `GameErrorCode::GACHA_CANDIDATE_REQUIRED`（19008）の `GameException` に変換する箇所は、`api/app` と `packages` の検索では見つからなかった（読んだ）。**つまり 19007・19008 は現行では出ない**（19006〜19010 は定義のみ。api.md 2.4）。図の `else` の枝は、**S3 で `GachaDrawException` を `GameException`（19007・19008）に変換した後の挙動**を示す（api.md 8 節 C6）。現行では業務エラーの 299 にならない可能性がある（実挙動は未確認）。
- 消費の不足の判定は消費の直前に所持を読んで行う（読んだ）。ダイヤとアイテムの不足のエラーコードは `BusinessLogicException` 側にあり、ここでは確かめていない（api.md を正とする）。
- 失敗の応答の冪等の保存: **業務エラー（299）も保存される**（title-to-home の冪等の表の記述を根拠。読んだ。実測はしていない。未確認）。`IdempotencyMiddleware` は 2xx（200 以上 300 未満）を保存し、299 はこの範囲に入る。それ以外（4xx・5xx）は保存せず処理中の印を消す（読んだ）。したがって**失敗後の再試行は新しい冪等キー**で行い、通信失敗（応答が届かなかった）の再送だけ同じキーを使う（api.md 2.1・9 節 A3 と同じ）。

### 2.2 日跨ぎ（1700）と、クライアントのログインのやり直し

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant S as サーバー
    participant SYS as system DB
    participant R as Redis

    Note over S: 日付の区切りをまたいだ（calcGameDayStart() が進み、sys_player.last_login_at が区切りより前になった）
    C->>S: POST /api/gacha/draw（新しい冪等キー。区切りの値は送らない）
    S->>R: 冪等の印 → プレイヤーロック
    S->>SYS: 読む: sys_player.last_login_at
    S->>S: 検証（BEGIN の前）: last_login_at < calcGameDayStart() → 1700
    S->>R: 299 の応答を保存（M1 の決定）→ ロック解放
    S-->>C: 299 DAY_CHANGED（1700）。書き込みなし
    Note over C: エラーを受けたら、その画面でログインのシーケンスを呼び直す<br/>（クライアントは DAY_START_TIME を持たず、区切りの時刻を計算しない）
    C->>S: POST /api/auth/login（新しい冪等キー）
    S->>SYS: sys_player.last_login_at を更新（既存の login）
    S-->>C: 200 trx_gacha_list, daily_last_reset_at = 更新後の daily_reset_at（新しい区切りの時刻） ほか
    C->>S: POST /api/gacha/draw（新しい冪等キー）
    S->>S: last_login_at >= 区切り → 通す
    S-->>C: 200 ... trx_gacha.daily_last_reset_at = 引いた後の値
```

注記:
- 1700 は BEGIN の前に判定するので、消費・進行・履歴は残らない。
- 299 は冪等キーで保存される（M1 の決定。2.1 の注記と同じ）。同じキーで再送すると保存済みの 1700 が返るので、**login の後の draw は新しい冪等キー**で送る。
- 判定は、サーバーが `sys_player.last_login_at` と今日の区切りを比べる（人の決定。api.md 4 節・8 節 C9）。draw の Post に区切りの値は入れない。

### 2.3 冪等キーの再送（保存済みの結果）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant S as サーバー
    participant R as Redis

    C->>S: POST /api/gacha/draw（同じ X-Unique-Request-Identifier）
    S->>R: 冪等キーを確認
    alt 保存済み（先の処理が 2xx で終わった）
        R-->>S: gzip の応答
        S-->>C: 200 同じ応答（ヘッダー X-Idempotency-Cache: HIT）。DB には触れない・ロックも取らない
    else 処理中（先の処理がまだ終わっていない）
        S-->>C: 409 error_code 40900（X-Idempotency-Cache: PROCESSING）
    else キーが無い（保存の期限切れ・別のキー）
        Note over S: 新規の処理として、図 1 と同じ流れ（別の抽選になる）
    end
```

読んだ範囲（`IdempotencyMiddleware`）:
- キーは「プレイヤー ID・`X-Unique-Request-Identifier`・パス」。キーが無い、GET、認証前のときは冪等を掛けずに通す。
- 先に `Cache::add` で処理中の印を付け（5 分）、同時の重複は 409（40900）。成功の応答は gzip で保存し、保存の期間は設定（既定 24 時間）。
- 業務エラー（299）も保存される（title-to-home の冪等の表の記述。読んだ。実測は未確認）。失敗後の再試行は新しいキー、通信失敗の再送だけ同じキー。
- 冪等はミドルウェア（Redis）の層で、**ガチャの履歴（`log_action_gacha_draw.unique_request_id`）は冪等の判定には使われていない**（読んだ範囲。`DrawUseCase` は ID を履歴に書くだけ）。
- 未確認: 保存の期間の実際の設定値（`security.idempotency.cache_ttl` の本番値）、Redis が落ちたときの冪等の挙動、保存が成功した後にクライアントへの応答が届かなかったときの挙動の実測、299 の保存の実測。

## 3. ログイン: POST /api/auth/login の応答に trx_gacha_list を足す

既存の login は `HomeUseCase`（読んだ）。ログボ配布 → `last_login_at` の更新 → trx の読み取り → カレンダー → `HomeResponse` の順。`trx_gacha_list` の読み取りは、**trx の読み取りの並び（trx_unit など）に足す**（設計。項目の形は api.md が正）。

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant S as サーバー
    participant MST as master DB（自分の版）
    participant SYS as system DB
    participant TRX as シャード
    participant R as Redis

    C->>S: POST /api/auth/login（Bearer, X-Unique-Request-Identifier）
    S->>R: 冪等の印 → プレイヤーロック（draw と同じミドルウェア）
    S->>SYS: 読む: sys_player（トランザクションの外）
    rect rgb(235, 245, 255)
    Note over S,TRX: executeWithTransaction（既存）
    S->>TRX: 既存: ログインボーナスの配布（更新前の last_login_at で判定）
    S->>SYS: 既存: sys_player.last_login_at を更新
    S->>TRX: 既存: trx_unit / item / wallet / diamond / equipment / stamina を読む
    S->>TRX: 【追加】読む: trx_gacha（プレイヤーの全行）
    S->>TRX: 【追加】その日の最初の login: 区切り（calcGameDayStart）を過ぎた行だけ daily_reset_at=今日の区切り、daily_draw_count=0 に更新（書く。同じトランザクション。行は作らない）
    S->>MST: 【追加】読む: mst_gacha の全件（キャッシュ）、イベントの期間（EventPeriodResolver）
    Note over S: 【追加】開催中のガチャ（is_active ＋ 期間。イベントに入っていればイベントのプレイ期間）を決め、<br/>行が無いガチャは既定値（current_step=1、回数 0）の要素にする（行は作らない）
    Note over S: 【追加】更新の対象は daily_reset_at が calcGameDayStart（DAY_START_TIME）より前（または null）の既存の行だけ<br/>（draw の checkAndResetDaily と同じ判定式。同じ日の 2 回目の login では対象が無く、更新しない）。trx_gacha_list の日次回数は更新後の値
    Note over S: 【追加】daily_last_reset_at = DB の daily_reset_at の値（更新後。行が無いガチャの既定値だけ calcGameDayStart()。ISO 8601。参考の値。日跨ぎの判定の基準ではなく、draw の Post には入れない）
    S->>SYS: 既存: カレンダー用の読み取り
    Note over S,TRX: コミット（既存と同じ。ガチャの追加による書き込みは、区切りを過ぎた trx_gacha の更新だけ。shard）
    end
    S->>R: 冪等レスポンスを保存 → ロック解放
    S-->>C: 200（既存の項目＋ trx_gacha_list ＋ daily_last_reset_at）
```

注記:
- 追加するのは `trx_gacha` の読み取りと、区切りを過ぎた既存の行の更新（その日の最初の login のみ。行は作らない。人の決定）。`HomeUseCase` は `DoesNotReturnUpdatedResources`（現在値を全て返すため `updated_resources` を使わない）なので、その方針に合わせる（読んだ）。
- 日付の区切り: 日次の回数は、ログインボーナスの日跨ぎ判定と同じ `DAY_START_TIME`（`ClockUtility`。既定は UTC 0 時）の区切りで判定する。ログイン時点で区切りを過ぎている行は、その日の最初の login で `daily_reset_at`・`daily_draw_count` を更新する（前の決定『読み替えだけで書かない』は取り消し）。draw の `checkAndResetDaily` は残し、更新済みなら何もしない（api.md と矛盾したら api.md が正）。
- 行が無いガチャ（まだ引いていない）は、**サーバーが既定値で返す**（U10 の結論。api.md 7 節）。対象は開催中のガチャ（api.md 3.2・7 節。`mst_gacha` の全件を読んで、`is_active` と期間で絞る。イベントに入っていればイベントの期間）。login で行は作らない（更新するのは区切りを過ぎた既存の行だけ）。
- 区切りの時刻は、login の応答の **`daily_last_reset_at`** で返す（U2 の決定。api.md 4 節）。値は DB の `trx_gacha.daily_reset_at` をそのまま返す（更新後は今日の区切り。行が無いガチャの既定値だけ `calcGameDayStart()`）。クライアントは区切りの時刻を計算しない。この値は日跨ぎの判定の基準ではない（判定はサーバーが `last_login_at` で行う。draw の 1700）。

## 4. トランザクション境界・ロックの順序

draw（読んだ）:
1. `auth.token` → `idempotency`（Redis に処理中の印）→ `player.lock`（Redis。`player_request:{id}`、保持 30 秒、待ち 5 秒）の順。ミドルウェアは `routes/api.php` のグループの並び順で動く。
2. 検証（ガチャの存在・有効・期間・消費の定義）は **BEGIN の前**。ここは master DB の読み取りだけ。
3. `executeWithTransaction` で BEGIN: system → 自分のシャード（`resolveNarrowedConnections` の順。`#[TransactionConnections]` の宣言は DrawUseCase に無い）。
4. コールバックの中の書き込みは QueryManager に積む。コールバックが終わると `flush()`（業務テーブルと PITR ログ）→ `execAllLogs()`（`log_*`。シャードと同じ接続）。
5. COMMIT は BEGIN した順（system → シャード）。COMMIT の前（コールバック・flush）の失敗は全接続を ROLLBACK し、`updated_resources` を捨てる。**COMMIT の途中で失敗すると、先に確定した接続は戻らない**（`UseCaseTrait` の個別の COMMIT。既知の制約）。この場合の整合の回復は、部分コミットの復旧手順による（未確認の範囲は S3 で確かめる）。
6. 応答の `updated_resources` は COMMIT の後に取り出して Response に付ける。
7. 2xx の応答を冪等として保存し、ロックを解放する。
8. 書く DB: **シャードのみ**（trx_gacha・消費の trx_*・景品の trx_*・log_action_gacha_draw）。system には書かない（読んだ範囲）。

login（設計）:
- 既存のトランザクション（`executeWithTransaction`）をそのまま使い、`trx_gacha` の読み取りと、区切りを過ぎた既存の行の更新（shard の書き込み）を足す。接続・ロックの順序は既存と変わらない。

デッドロックについて: draw はプレイヤーロックでプレイヤー単位に直列化されるため、同じプレイヤーの draw と login が同時に動いても、トランザクションが重ならない（ロックが掛かる範囲の確認は下の 5 節）。DB の行ロック（`selectXxxForUpdate`）は、draw の経路では読んだ範囲に出てこなかった。

## 5. 読んだ / 未確認（U7）

### 読んだ（コードを読んだ。実行はしていない）
- ルート: `POST /gacha/draw` と `POST /auth/login` は、同じ `auth.token`・`idempotency`・`player.lock` のグループの中にある（`api/routes/api.php`）。
- 冪等の保存: キーの作り方、処理中の印（5 分）、2xx のときだけ保存、gzip、TTL の設定キー（`IdempotencyMiddleware`）。
- プレイヤーロック: 取得の失敗は 409（40900）、Redis に繋がらないときは 503（50300）。GET は掛けない（`LockPlayerRequest`）。
- DrawUseCase の手順 1〜10、日次リセット（`DAY_START_TIME` の区切り）、日次の上限の判定、消費（ダイヤ・有償ダイヤ・アイテム。不足は例外）、景品の付与（`ResourceDeliveryService`）、進行の更新、履歴の書き込み。
- `executeWithTransaction` の BEGIN・flush・execAllLogs・COMMIT・ROLLBACK の順序。
- `HomeUseCase`（login）の流れ。

### 未確認（確かめていない。実行した結果も無い）
- 冪等キーの保存の**本番の設定値**（有効かどうか・TTL）、Redis 障害時の挙動、業務エラー（299）が保存されるか。
- プレイヤーロックが掛かる範囲の**実際の挙動**: ミドルウェアがグループに付くことは読んだが、同時の draw と login を直列化できているかを、テストでも実行でも確かめていない。ロックの掛かっていないエンドポイントの有無も全件は調べていない。
- `GachaDrawException`（候補の未指定）が業務エラー（19007・19008）に変換される箇所は**見つからなかった**（読んだ。現行では出ない。S3 で変換する）。変換が無いときの実際の応答（HTTP ステータス）は未確認。ダイヤ・アイテムの不足のエラーコードの値も未確認。
- 10 回で 10 件の景品に同じものが重なるときの付与の合算の挙動、`position=0` のボーナスが通常の景品を上書きする挙動（`GachaDrawService` は、ランダム位置に代入するため、既にある景品を置き換えうるように読めるが、意図かは未確認）。
- 確定枠の候補のマスターが配信の対象に入っているか（Nexus の U11）。
- login の応答の `trx_gacha_list`・`daily_last_reset_at` の実装。この文書の login の図は、読み取りと更新を足す位置と日付の扱いの設計であり、実装・テストはまだ無い。項目の形・既定値の扱いは api.md（確定）が正。

## 6. 関連

- 全体設計: Nexus の `docs/design/gacha/overview.md`
- 同じ層: [api.md](api.md)（正）、[db.md](db.md)
- 書き方の例・login の既存の流れ: `docs/design/title-to-home/sequence.md`
- トランザクションの仕組み: `docs/design/write-transaction-shard-narrowing.md`
