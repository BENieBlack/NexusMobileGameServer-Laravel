# お知らせ（information）シーケンス設計（S2）

機能 `information` のサーバーの通信シーケンス。対象は (1) login での一覧の取得、(2) `POST /information/list`（再取得）、(3) 本文の取得（静的ファイル。サーバーの API を通らない）、(4) 異常系（認証なし・メンテナンス・排他・DB 例外・0 件）、(5) トランザクション境界・冪等・排他。

- 要件: `Nexus/docs/requirements/information.md`（**仕様の正本**）、全体設計: `Nexus/docs/design/information/overview.md`（4.2 節に概要のシーケンス図がある）
- DB: [db.md](db.md)、API: [api.md](api.md)（項目・エラー・冪等の根拠）
- 凡例: 「読んだ」= コードを読んだだけ。「未確認」= 読んでも実行してもいない（確かめる段階を添える）。新規の機能で実装はまだ無い（S3）ので、図は**設計**（実行の結果ではない）。サーバーは main `05e01748`。

## 0. 共通の前提（読んだ）

- 認証後の API は `maintenance` → `platform` → `master.version` → `auth.token` → `idempotency` → `player.lock` の順（`api/routes/api.php`）。`list` も login も同じ。
- `player.lock` は GET 以外の認証済みのリクエストを、同じプレイヤーごとに直列にする（最大 5 秒待ち、取れなければ 409。Redis 不達は 503）。読み取りの `list` も対象。
- `idempotency` は `X-Unique-Request-Identifier` があるときだけ働く。2xx の応答を 24 時間保存し、同じキーの再送に返す。無ければ素通り。
- お知らせの読み取りは、`SysInformationRepository`（`selectWithoutCache()`。キャッシュなし）だけ。プレイヤーごとの状態・trx・mst・Redis のキャッシュを使わない。
- 現在時刻は `ApiSession::getNow()`（リクエスト時刻）を `Y-m-d H:i:s` にして渡す（db.md 4 節）。

## 1. login（`POST /auth/login`）— 一覧を応答に載せる

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant MW as ミドルウェア群
    participant H as HomeUseCase
    participant I as InformationListService
    participant R as SysInformationRepository
    participant DB as system DB (sys_information)

    C->>MW: POST /auth/login（X-Unique-Request-Identifier あり）
    MW->>MW: maintenance → platform → master.version → auth.token
    MW->>MW: idempotency（未保存なら予約）→ player.lock（取得）
    MW->>H: AuthController::login → HomeUseCase::handle(sysPlayerId)
    H->>H: validation()（sys_player の存在確認。既存。トランザクションの外）
    Note over H,DB: お知らせの読み取りは executeWithTransaction の外（N12。api.md 2.3 節）
    H->>I: findPublishedList(now)（Contract: InformationListInterface）
    loop カテゴリ 4 つ（important・event・maintenance・bug）
        I->>R: selectPublishedByCategory(now, category, 10)
        R->>DB: SELECT ... WHERE category=? AND start_at<=now AND (end_at IS NULL OR end_at>now) ORDER BY display_order DESC, start_at DESC, id DESC LIMIT 10
        DB-->>R: 0〜10 行
    end
    I->>I: 全件（最大 50）を display_order 降順 → start_at 降順 → id 降順に並べ直す
    I-->>H: SysInformation の配列（例外のときは下の例外の分岐へ）
    Note over H: executeWithTransaction 開始（既存。sys・trx・log）
    H->>H: ログインボーナス配布・last_login_at 更新・所持データ読み取り（既存）
    H->>H: HomeResponse（informationList を含む）
    Note over H: flush → コミット（書き込みは既存分のみ。お知らせは読まない・書かない）
    H-->>MW: HomeResponse
    MW->>MW: idempotency: 2xx なので応答を gzip で 24 時間保存 → player.lock 解放
    MW-->>C: 200（既存のキー＋information_list）
```

- お知らせの 4 回の SELECT は、**トランザクションの外**（`executeWithTransaction` の前。`validation()` の `sys_player` の読み取りと同じ位置づけ。api.md 2.3 節）。トランザクションの境界は既存のまま（`HomeUseCase` の `executeWithTransaction`）。お知らせのための書き込み・ログ・`updated_resources` は無い。
- **お知らせの SELECT が例外になったとき（決定。人 2026-12-05。N12）**: `HomeUseCase` が例外を捕まえ、`Log::error` を出して `information_list` を `[]` にし、**login は成功する**（ログインボーナスの配布・`last_login_at` の更新は通常どおり）。トランザクションは読み取りの失敗の影響を受けない（外で読むため）。

```mermaid
sequenceDiagram
    autonumber
    participant H as HomeUseCase
    participant I as InformationListService
    participant DB as system DB
    participant L as ログ

    H->>I: findPublishedList(now)
    I->>DB: SELECT（カテゴリごと）
    DB--xI: 例外（テーブル未作成・列の不整合・接続断など）
    I--xH: 例外をそのまま投げる（握りつぶさない）
    H->>L: Log::error（sys_player_id・error・file・line・trace）
    H->>H: informationList = []
    Note over H: この後は通常どおり executeWithTransaction → 200（information_list: []）
```

  - **リスク**: 空の一覧で 200 が返るので、障害に気づきにくい。検知はログ（`error`）に依存する。障害の間は login のたびに `error` が 1 行出る。応答は 2xx なので、冪等ミドルウェアが空の一覧の応答を 24 時間保存する（同じキーの再送には空の一覧が返る）。
  - **未確認（S3 で確かめる）**: 外での読み取りが失敗した直後に、同じ system 接続で `beginTransaction` が成功すること（接続断以外の SQL の例外では成功する見込みだが、実行していない）。
  - `POST /information/list` は握りつぶさず 500 で返す（仮置き。api.md 2.3 節）。
- 0 件のときは `information_list` が `[]` で、login は成功する（異常ではない）。

## 2. `POST /information/list` — 再取得

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant MW as ミドルウェア群
    participant U as ListUseCase (Information)
    participant I as InformationListService
    participant R as SysInformationRepository
    participant DB as system DB (sys_information)

    C->>MW: POST /information/list（X-Unique-Request-Identifier は付けない）
    MW->>MW: maintenance → platform → master.version → auth.token
    MW->>MW: idempotency（キーが無いので素通り）→ player.lock（取得）
    MW->>U: InformationController::list → ListUseCase::handle()
    Note over U: トランザクションなし（読み取りのみ）
    U->>I: findPublishedList(now)
    loop カテゴリ 4 つ
        I->>R: selectPublishedByCategory(now, category, 10)
        R->>DB: SELECT ... LIMIT 10（1 節と同じ）
        DB-->>R: 0〜10 行
    end
    I->>I: 全体を並べ直す
    I-->>U: SysInformation の配列
    U-->>MW: ListResponse（information_list）
    MW->>MW: player.lock 解放
    MW-->>C: 200 {information_list: [...]}
```

- login の応答の `information_list` と、**同じ `findPublishedList()` を使う**ので、同じ時刻なら同じ内容・同じ並びになる（api.md 5.2 節）。
- 書き込み・ログ・`updated_resources` なし。冪等キーは付けない。付けると 2xx の応答が 24 時間保存され、同じキーの再送に古い一覧が返る（api.md 2.2 節。クライアントに送らせない）。

## 3. 本文の取得（静的ファイル。サーバーの API を通らない）

```mermaid
sequenceDiagram
    autonumber
    participant C as クライアント
    participant N as 配信先（開発: api-nginx / 本番: CDN など）
    participant F as api/public/information/*.html

    Note over C: url = 一覧の url（相対パスは API の origin に付ける。絶対 URL はそのまま）
    C->>N: GET {origin}/information/xxx.html（認証なし）
    alt ファイルがある
        N->>F: try_files（開発のみ。存在すればそのまま返す）
        F-->>N: HTML
        N-->>C: 200 text/html
    else ファイルが無い・配信先が不通
        N-->>C: 404 等 / 通信失敗
        Note over C: エラーの文言と再試行。既読にしない。一覧の画面は残る（F8・N5。クライアント側の扱い）
    end
```

- 開発・確認用は `docker/api-nginx/api-nginx.conf` の `root /var/www/html/public;` と `try_files $uri $uri/ /index.php?$query_string;`（読んだ）で静的に返る見込み。**実際の配信は未確認**（S3 で `curl -I` で確かめる）。存在しないパスは `index.php`（Laravel）へ回り、404 になる見込み（未確認。S3）。
- 認証・冪等・`player.lock` は関係しない（サーバーの PHP を通らない）。認証なしで取れるので、秘密にしたい内容は置かない。
- 本番は CDN などの別の配信先で、`url` が絶対 URL（Q2）。この設計は配信先に依存しない。

## 4. 異常系

| 状況 | どこで止まるか | 応答 | お知らせの処理 |
| --- | --- | --- | --- |
| 認証なし・トークン不正 | `auth.token` | 401 `{"error": string}` | 実行されない（DB を読まない） |
| メンテナンス中 | `maintenance` | 503（`title`・`start_at`・`end_at` を含む） | 実行されない |
| 同じプレイヤーの別リクエストが 5 秒以上処理中 | `player.lock` | 409・40900 | 実行されない。クライアントは再試行 |
| ロックの置き場（Redis）不達 | `player.lock` | 503・50300 | 実行されない |
| 同じキーの login が処理中 | `idempotency` | 409・40900（`X-Idempotency-Cache: CONFLICT`/`PROCESSING`） | 実行されない |
| 同じキーの login の再送（保存済み） | `idempotency` | 保存済みの 200（`information_list` は最初の応答のまま。最大 24 時間） | 実行されない（応答を返すだけ） |
| `sys_information` の読み取りの例外（テーブル未作成・列の不整合・DB 不達など） | `InformationListService` / Repository | login: **200（`information_list: []`。例外は `HomeUseCase` が捕まえ、`Log::error`）**。list: 500（`_BaseController::handleException`） | login: トランザクションの外で読むので、巻き戻らず login は成功する（1 節）。list: そのまま失敗 |
| 公開中が 0 件 | - | 200・`information_list: []` | 正常。エラーにしない |
| enum にない `category` の行が DB にある | - | 200（その行は出ない） | 4 つのクエリのどれにも当たらない（db.md 2.1 節）。エラーにしない |
| 上限（10 件）を超えた古いお知らせ | - | 200（出ない） | 行・本文は残る。エラーにしない |

業務エラー（HTTP 299）は無い（api.md 4.4 節）。

## 5. トランザクション境界・冪等・排他のまとめ

| API | トランザクション | 書き込み | 冪等キー | `player.lock` |
| --- | --- | --- | --- | --- |
| `POST /information/list` | なし | なし | 付けない（付けると古い一覧が 24 時間返る） | 通る（読み取りでも。409・503 がありうる） |
| `POST /auth/login`（追加分） | `executeWithTransaction` の**外**（`handle()` の頭）で読む。失敗は捕まえて `[]` | お知らせは読むだけ（既存の書き込みは変わらない） | 既存のとおり（クライアントは毎回付ける。応答ごと 24 時間保存） | 既存のとおり |
| 本文の取得 | なし | なし | なし | なし（サーバーの PHP を通らない） |

- 排他の競合が起きうるのは `player.lock` だけ。お知らせの行を同時に更新しうる API は無い（運営が DB を直接更新する。その最中に読まれても、行単位の読み取りで、中途半端な行は読まない。複数行の更新を一括で見せたいときは、運営がトランザクションで更新する運用にする。運用の話で、設計の範囲外）。
- 公開期間の変更は、次の login・`list` から反映される（キャッシュなし。N8）。クライアントが保持している一覧（login で受け取ったもの）は、`list` で再取得するまで変わらない（overview N3）。

## 6. 確かめた場所と未確認

| 事実 | 場所 |
| --- | --- |
| ミドルウェアの順・グループ | `api/routes/api.php`、`api/bootstrap/app.php` |
| 冪等・`player.lock` の挙動 | `packages/nexus-core-security/src/Middleware/IdempotencyMiddleware.php`、`api/app/Http/Middleware/LockPlayerRequest.php` |
| login の流れ（`executeWithTransaction`・読み取り・`HomeResponse`） | `api/app/Http/Controllers/AuthController.php`、`api/app/Domain/Login/UseCases/HomeUseCase.php` |
| エラーの形式（401・503・299・500） | `.claude/api.md`、`api/app/Http/Controllers/_BaseController.php` |
| nginx の静的配信の設定 | `docker/api-nginx/api-nginx.conf` |
| mailbox の `list`（トランザクションなし・冪等キーなし） | `docs/design/mailbox/sequence.md` 1 節 |

**未確認**（確かめる段階）: `api/public/information/` の実配信と存在しないパスの応答（S3）／外での読み取りが失敗した直後に同じ system 接続でトランザクションを開けること・SQL の例外の後に login が通ること（S3）／`Log::error` が本番の監視に流れるか（運用）／login の `information_list` の読み取りが login 全体の所要時間に与える影響（S3 の後）／クライアントが `list` に冪等キーを付けないこと（S4）。
