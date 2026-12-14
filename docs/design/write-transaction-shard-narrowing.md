# 書き込みトランザクションの接続の絞り込み設計（`executeWithTransaction()` の BEGIN / COMMIT の対象）

`App\Traits\UseCaseTrait::executeWithTransaction()` が、書き込みのたびに**全シャード**で BEGIN / COMMIT する現状を、「既定は system＋リクエストのプレイヤー自身の shard だけ」に絞る設計。実装は 7.1 の PR 1〜3（`narrow` はフラグで切り替え。既定は `all` のまま）。1 本の判断文書なので 1 ファイル（他の `docs/design/*/` の api.md・db.md・sequence.md の構成は取らない。`docs/design/api-trace/design.md` と同じ扱い）。

- 根拠の数字は [docs/measurements/write-transaction-connections.md](../measurements/write-transaction-connections.md)（以下「計測」。マージ済み。再計測はしていない）から引く。節番号は計測の節。
- 凡例: 「確認」= このリポジトリのコードを読んで確かめた。「計測」= 計測文書の数字。「推測」= 読んでも確かめていない見立て。「仮置き」= AI の既定案（人が決める。未決は 9 節と「残るタスク」に一覧）。
- 触るコード: `api/app/Traits/UseCaseTrait.php`、`packages/nexus-core/src/Pitr/`（`LogsChanges`・`TrxChangeLogger`・`ShardMapper`）、`packages/nexus-core/src/UnitOfWork/Persistence/QueryManager.php`、`api/app/Persistence/ApiSession.php`。

## 決定の記録

| 項目 | 状態 |
| --- | --- |
| 案の選択（9 節 1） | **決定: 案 B で進める**（人が決定。2026-12-08） |
| 実装 PR 1（`transaction_scope` と `detect`。7.1） | **マージ済み（#130）** |
| 実装 PR 2（PITR ログを自分の shard に書く。P1） | **マージ済み（#132）** |
| 実装 PR 3（`narrow` の実装。7.1） | **マージ済み（#133）**。既定は `all` のまま（PR 4 で変える）。9 節 10 の順序規則は、実装した (1)〜(4)・(3a) で確定（人が決定。2026-12-09）。**（改定: 2026-12-13。本番未リリースのため。人が決定。(3)(3a) の「安全側の後追い BEGIN」の分岐は廃止し、(1)〜(4)（(3a) を除く）に確定し直す。9 節 10・4.5 参照）** |
| 直接書き込みの実行時の検査（#134。7.1） | **マージ済み（#134）**。**決定: 現状の挙動を許容する**（人が決定。2026-12-09。9 節 13）。**（改定: 2026-12-13。本番未リリースのため。人が決定。本番分岐〔`Log::error` のみで継続〕を廃止し、非本番と同じ例外に統一する。別の実装 PR で `DirectWriteGuard` を直す。9 節 4・13 参照）** |
| 直接書き込みの静的な検査（#135。7.2） | **マージ済み（#135）**。**決定: ルールの範囲は現状の広さ、許可リストは 3 件**（人が決定。2026-12-09。9 節 11・12） |
| 宣言外の書き込みの挙動（9 節 4） | 旧決定: 非本番は例外、本番は (a)（人が決定。2026-12-08）。**改定: 2026-12-13。本番未リリースのため、本番か非本番かに関わらず常に例外（`LogicException`）で止め、BEGIN 済みの全接続を ROLLBACK する。本番向けの安全側継続〔(a)〕は廃止する（人が決定。9 節 4 参照）** |
| 9 節の項目 2・3・7・8 | **決定**（人が決定。2026-12-09。各項目に記録。7 は別設計として切り離す）。**（改定: 2026-12-13。本番未リリースのため、9 節 2・3・7・8 はいずれもこの改定で内容が変わった。各項目参照）** |
| 9 節の項目 5・6・9・10・11・12・13 | **決定**（人が決定。2026-12-09。各項目に記録）。うち 9 節 10・13 は **2026-12-13 に改定**（各項目参照） |
| 2026-12-13 の改定（本番がまだリリースされていないことを踏まえた上書き改定） | 以下 A〜F を人が決定。詳細は各節・9 節参照。A: 宣言外の書き込み検出時の挙動を全環境で例外＋ROLLBACKに統一し、本番の安全側継続を廃止（9 節 4・9 節 10・9 節 13・4.5・7.1）。B: 既存の `log_change_trx`（`trx1` 行を含む）をバックフィルして正しい shard へ補正する（5.4・9 節 3）。C: PR 4 と PR 5 を 1 本へ統合し、`transaction_scope` フラグと `all`/`detect` モードを最初から残さない（7.1・9 節 8）。D: QA 測定結果の判断基準は事前に決めず、人がその場で判断する（9 節 2）。E: 楽観ロックの課題化は SA2 完了後に起こす（9 節 7）。F: 「残る未決」の表を整理し、解消した項目を削除し「洗い出しの実施」と「QA での `narrow` 測定の具体的な手順・結果の載せ先」の 2 件を残るタスクとして残す |
| 残る未決・残るタスク | 9 節末尾「残るタスク」に一覧（洗い出しの実施〔7.3 の `DB::connection()` などの洗い出しと QA の `detect` 確認〕と、QA での `narrow` 測定の具体的な手順・結果の載せ先〔7.3〕の 2 件。後者は 1 点未解消のまま残り、ほかは 2026-12-13 の改定で解消・方針確定した） |

## 1. 現状と問題

### 1.1 現状（確認）

`runTransaction()` は callback より前に、`resolveActiveConnections()` が返す全接続で `beginTransaction()` し、最後に全接続を commit（失敗時は全接続を rollBack）する。返す接続は `config('database.pitr.active_shard_connections')`（`shard1`〜`shardN`。N は `DB_SHARD_COUNT`）に対して `[system, shard1, shard1, shard2, shard2, ...]` で、log 用の接続名が shardN と同名のため同じ接続が 2 回入る。同名の 2 回目の BEGIN は `SAVEPOINT` になる。

つまり BEGIN の対象は、そのリクエストが書くかどうか・どの shard のプレイヤーかに関係なく、**常に system＋全 shard**。

### 1.2 計測の数字（出典: 計測 要点・2.・3.）

| 項目 | 数字 |
| --- | --- |
| 物理接続 | 4 本（system＋shard1〜3。開発 `DB_SHARD_COUNT=3`）。エントリは 7 |
| BEGIN 全体（実 HTTP、N=3） | 平均 2.84 ms（p95 3.13 ms）。内訳は接続確立 2.23 ms（78%）・START TRANSACTION 0.36 ms（13%）・SAVEPOINT 0.25 ms（9%） |
| 接続確立は誰のぶんか | shard の 3 本（1 本 0.71〜0.79 ms）。system は BEGIN 前に接続済み。shard の接続は 260 / 260 リクエストで BEGIN の時点で未接続（永続接続なし）。プレイヤーが属さない shard3 にも毎回接続している |
| COMMIT 全体 | 平均 1.40 ms。書き込みのない接続の COMMIT は約 0.13 ms |
| 他プレイヤー・自分以外の shard の**業務テーブル**への DML | テストが通した UseCase 44 本で 0 本（コミットした 1026 窓で 0 件） |
| 自分以外の shard へ出る DML | PITR ログ `log_change_trx` だけ。**常に shard1**。該当 UseCase は 16 / 44 |
| COMMIT 中の他 shard への DML | テストでは Friend / Guild の通知 5 本（`trx_notification`）。本番は `afterCommit()` のキュー（Redis）で、リクエストのトランザクションの外 |
| BEGIN したが SQL が出なかった接続 | 実 HTTP の書き込み 5 API で物理 4 本のうち 2.92〜3.00 本 |

### 1.3 問題

1. **コストが shard 数に比例する。** BEGIN の接続確立は shard の本数ぶん発生し、その大半は何も書かない接続に使われる。shard を増やすほど、全書き込み API が遅くなる（計測の見積もりでは 1 シャードあたり 0.9〜1.0 ms 前後。単純な足し算で、実測の差ではない）。
2. 自分が属さない shard にも、リクエストごとに接続が張られる（DB 側の接続数・`Connections` 累計も増える。計測 3.4）。
3. 「全シャードで同時に BEGIN」の根拠は、`docs/archive/trx_pitr_synchronized_transaction.md` の「ログ専用 DB と trx を同時に確定させる」だった。ログ専用 DB は廃止され、log_* は shardN に同居する（同文書の冒頭注記・確認）。いま同時に BEGIN する必要があるのは「書き込みが出る接続」だけで、全 shard ではない（確認。業務テーブルの他 shard 書き込みが 0 件という計測と合う）。

### 1.4 計測の限界（推測を含む。判断のときに忘れない）

- 1 台のマシン（Apple M4）の全コンテナ同居で、DB へのネットワーク遅延はほぼ 0。**接続確立 0.7〜0.8 ms は本番の別ホスト・複数 AZ では大きくなる**（TCP・認証・設定の往復が増える。幅は未測定）。絞り込みの効果は本番のほうが大きい見込みだが、数字は持っていない。
- 1 回分の実行。実 HTTP のプレイヤーは 1 人（shard2）で、shard3 のプレイヤーは未確認。
- テストの窓の比率（sys だけ 24 本・自分の shard だけ 14 本・両方 6 本）は本番の負荷の比ではない。
- 計測の対象は UseCase 44 / 45 本（`Chat/GuildRoom` は未計測）。テストが通らない分岐の DML は見えていない。**だから 4 節の検出（宣言外の書き込みを見つける仕組み）を設計の中心に置く。**

## 2. 前提として確認したこと（コード）

| # | 事実 | 設計への効き方 |
| --- | --- | --- |
| a | 認証済みのリクエストは、ミドルウェアが `ApiSession` にプレイヤーを載せる。`resolveConnectionNameForPlayer()` が `sys_sharding_node_player`（Redis に 1 時間キャッシュ）から自分の shard を引く。TiDB モードは常に `shard1` | 自分の shard は BEGIN の前に引ける（認証後の UseCase のみ。`ApiSession` 未設定のコンソール実行〔`MigrateVersionsCommand` など〕は対象外で、自分の shard は無い） |
| b | `SignUpUseCase` は **callback の中で** `sys_player` を作り、`shardAssigner->assign()` で割り当て、`ApiSession::setSysPlayerId()` してから trx（初期付与）を書く | BEGIN の時点で自分の shard が不明。「既定 = 自分の shard」が成立しない UseCase がある（4.3） |
| c | `BatchExecutor` の各操作は `connection` を持つ。Trx / Log Repository は `getConnection()` でプレイヤーの shard を解決する（`setConnection()` で固定も可） | flush 時に「どの接続へ書くか」を一覧できる（検出の足場） |
| d | PITR ログは `LogsChanges` の 3 か所（INSERT / UPDATE / DELETE。41・72・101 行）が `shardConnection: $this->connection` を渡す。`_BaseTrxRepository::$connection` の既定値は `'shard1'`。`TrxChangeLogger::logBatch()` は `ShardMapper::resolveLogConnection()` で `shardN` を得てそこへ書く | **PITR ログは shard1 固定**（計測 2.4 と一致。確認）。絞り込みと直接ぶつかる（5 節） |
| e | `executeReadOnly()` が既に「積まれた書き込みを検知し、非本番は `LogicException`・本番は `Log::error` ＋キューを捨てる」仕組みを持つ。ただし見るのは `hasPendingWrites()`（キューの有無）だけで、**接続の突き合わせはしていない** | 報告の作法（非本番は例外・本番はログ）は揃えられるが、宣言外の接続を判定する中身は新規実装（3.2） |
| f | FOR UPDATE は `assertInTransactionForLock()` が `transactionLevel() === 0` なら `LogicException`（計測 4.5） | FOR UPDATE を使う接続は BEGIN 済みでなければならない（案 C の難所） |
| g | `WalletItemMigrator` は `DB::connection($connection)->transaction(...)` で自前のトランザクションを張る（`ItemService` 経由で UseCase の中からも呼ばれうる） | 外側が BEGIN していない接続でも動くが、外側のトランザクションとは別の確定になる（4.4） |
| h | `SendNotificationJob` は `afterCommit()`。受け手の shard は `resolveConnectionNameForPlayer()` で引き、リクエストのトランザクションの外で書く | 他 shard への通知は「宣言する接続」ではない（4.2） |
| i | `.claude/architecture.md` 7 節に「課金（`_BaseBuyUseCase`）のように別の仕組みでトランザクションを持つものは個別」とあるが、`_BaseBuyUseCase` は `executeWithTransaction()` を呼んでいる（113 行） | 食い違い（5 節末・8 節の報告事項）。絞り込みの対象に課金も入る |

## 3. 案の比較

### 3.1 案 A: 現状維持

- コスト: 変更なし。shard 数に比例して遅くなり続ける。
- リスク: なし（今のまま）。ただし shard を増やす計画があるなら、全書き込み API の BEGIN が shard 数に比例して悪化する。
- テスト容易性: 変更なし。
- 移行の手間: なし。
- 付記: **ゼロリスクの小さな改善**として、`resolveActiveConnections()` が同じ接続名を 2 回入れているのを重複排除すると、SAVEPOINT（約 0.08 ms × shard 数。計測 3.2 の合計 0.25 ms ぶん）が消える。意味は変わらない（同名の 2 回目は入れ子になるだけ）。案 A を選ぶ場合でもやる価値がある（仮置き。実装時に COMMIT の入れ子段数も 1 回に減ることを確かめる）。

### 3.2 案 B: 既定を system＋自分の shard にする。例外は UseCase が宣言し、宣言外の接続への書き込みは flush 時に検出して例外

- 仕組み: `runTransaction()` が BEGIN の対象を「`system`＋（プレイヤーが分かるなら）自分の shard＋UseCase が宣言した接続」にする。`QueryManager::flush()` / `execAllLogs()` が、実行する操作の接続（2 節 c）と PITR ログの接続を、BEGIN 済みの接続の集合と突き合わせる。**集合に無い接続への書き込みは、その DML を出す前に検出する**（DML を出してしまうと自動コミットで確定し、戻せない）。
- コスト: 接続数が shard 数に依らず一定（system＋1 本）。BEGIN は計測の cold（接続確立 0.7 ms 前後＋START TRANSACTION 0.09 ms）が自分の shard の 1 本だけ。1 シャードあたり 0.9〜1.0 ms（計測 7 節 3.）が shard N−1 本ぶん減る見積もり（開発 N=3 で約 2 ms。推測。省いた形での応答時間は測っていない）。ただし**自分の shard に SQL が出ない UseCase（system だけに書く 24 / 44 本。テスト N=2 の値で、本番の比率ではない。自分の shard だけ 14・両方 6）でも自分の shard へ接続する**（接続確立 0.7 ms ぶんは残る）。
- リスク: 
  - 宣言漏れ。flush 時の検出の根拠（確認）: `QueryManager` の `flush()` / `execAllLogs()` が使う `BatchExecutor` の各操作は `connection` を持ち、PITR ログも `TrxChangeLogger::logBatch()` が接続ごとにグループ化してから書くので、DML を出す**前**に BEGIN 済みの集合と突き合わせられる。**限界**: (1) 検出できるのは `flush()` / `execAllLogs()` 経由の書き込みだけ（PR 3 までの `QueryManager` の監査の話。**直接書き込みは、実行時の検査〔#134。挙動は決定。9 節 13〕で SQL 実行後に検出する。詳細は 7.1**）。Eloquent 直書き（通知ジョブなど）や `WalletItemMigrator` の `DB::connection()->transaction()` は見えない。(2) 接続は `getConnection()` が**実行時に**解決するので、静的な検査（7.2 の architecture テスト）では洗えない。(3) `executeReadOnly()` は `hasPendingWrites()` でキューの有無を見るだけで接続の突き合わせはしていない。つまり「`executeReadOnly()` と同じ作法」は報告の作法（非本番は例外・本番はログ）の話で、**判定の中身（接続の突き合わせ）は新規実装**。BEGIN 外の接続への直接書き込みは自動コミットで確定する（原子性が崩れる）。
  - 読み取り・行ロック（絞ると他 shard の SELECT は BEGIN 外になる）。`_BaseTrxRepository::selectForUpdate()`（`api/app/Repositories/Shard/_BaseTrxRepository.php` 73〜80 行）は `getConnection()` の接続で `assertInTransactionForLock()` を呼ぶので、**他 shard の trx を FOR UPDATE する UseCase があれば `LogicException`** になる。現状の FOR UPDATE の trx は自分の shard（計測 4.2 の (i)。Mailbox・`WalletItemMigrator`）だけで影響は出ない見込みだが、「他 shard を読む・ロックする UseCase が無いこと」を確認事項に入れる（7.2）。他 shard の普通の SELECT は自動コミットの読み取りになる。
  - 認証前の UseCase・sign_up は自分の shard が BEGIN 時点で不明（2 節 b。4.3）。
  - PITR ログの shard1 固定（5 節）。放置すると、shard2 以降のプレイヤーの書き込みはすべて「宣言外」に見える。
- テスト容易性: 高い。宣言と実際の書き込み先の突き合わせは flush の 1 か所で、テストで「宣言外へ書く UseCase」を作れば例外になることを確かめられる（7.2）。
- 移行の手間: 中。UseCase の宣言は例外的な数（4 節の調べでは Friend / Guild の通知は宣言が要らない見込みで、宣言が要るのは sign_up 系・認証前・PITR ログの扱い次第）。既定に乗る UseCase は変更なし。

### 3.3 案 C: 書き込みが出た接続だけ遅延 BEGIN

- 仕組み: BEGIN をせずに callback を始め、各接続への最初の SQL（または flush の最初の DML）の直前にその接続で BEGIN する。
- コスト: BEGIN の接続確立は「SQL が出る接続」だけ。案 B より小さい（sys だけに書く UseCase は自分の shard へ接続しない）。ただし**計測では system は BEGIN 前に接続済みで、案 B との差は「自分の shard に何も出ない UseCase の自分の shard の接続確立 0.7 ms 前後＋START TRANSACTION / COMMIT 約 0.2 ms」だけ**（推測。計測の 24 / 44 は本番比率ではない）。
- リスク（大きい）:
  - callback 内の読み取りが BEGIN の前に出る。今は callback 内の SELECT もトランザクション内（`runTransaction()` のコメント・`architecture.md` 7 節）。遅延すると、最初の書き込みまでの SELECT は自動コミットで、トランザクションの**スナップショットが変わる**（REPEATABLE READ の起点が後ろにずれる）。「読む → 計算 → 書く」の規約が前提にしている一貫性の確認が全 UseCase で要る。
  - FOR UPDATE は BEGIN 済みが前提（2 節 f）。FOR UPDATE の最初の SQL で BEGIN するフックが要る（接続層への介入。`DB::beforeExecuting` 等。実装は未確認）。
  - COMMIT の順序・部分失敗: BEGIN した接続の集合が実行中に増えるため、途中で失敗したときのロールバックの対象の管理が増える。
- テスト容易性: 低い。どの SQL で BEGIN されたかの順序依存になり、テストの外側トランザクション（`DatabaseTransactions` が全接続をラップし、BEGIN が SAVEPOINT になる。計測 6 節）の下では「遅延 BEGIN された」ことを観測しにくい（推測）。
- 移行の手間: 大。接続層のフックと、全 UseCase のスナップショットの再確認。

### 3.4 比較表

| | 案 A 現状維持 | 案 B 宣言＋flush 検出 | 案 C 遅延 BEGIN |
| --- | --- | --- | --- |
| BEGIN の接続数 | 1＋N（常に全 shard） | 2（system＋自分）＋宣言 | 実際に SQL が出た接続だけ |
| shard 数への依存 | 比例 | なし | なし |
| 読み取りのスナップショット | 変わらない | 変わらない（自分の shard 内） | **変わる（遅延より前の SELECT は外）** |
| FOR UPDATE | 変わらない | 変わらない（system・自分の shard は BEGIN 済み） | 最初の SQL でフックが要る |
| 宣言漏れ | なし | flush で検出（QueryManager 経由のみ） | 起きない（出た接続で BEGIN する） |
| 実装の大きさ | なし | 中 | 大 |
| テスト容易性 | 現状どおり | 高い | 低い |

## 4. 推奨案と例外の宣言

### 4.1 採用: 案 B（人が決定。2026-12-08。9 節 1）

根拠（計測に基づく）:

1. 他プレイヤー・他 shard の業務テーブルへのトランザクション内 DML は 44 UseCase で 0 件。「自分の shard だけ」で足りる事実がある（計測 2.4）。
2. BEGIN の 78% は接続確立で、それは shard の本数に比例する。絞ると**一定**になる。shard 追加のたびに全 API が遅くなる構造をなくせる。
3. 案 C との差は小さく（3.3）、C だけが読み取りのスナップショットと FOR UPDATE のフックという大きなリスクを持つ。B は BEGIN の位置を変えない（callback より前）ので、トランザクション内の読み取りの意味が変わらない。
4. 宣言外の検出は、報告の作法を `executeReadOnly()` に揃えられる（**非本番は `LogicException`、本番は `Log::error` ＋ DML の前にその接続で BEGIN を足して続行**〔9 節 4 の (a)。人が決定〕。2 節 e）。判定の中身（接続の突き合わせ）は新規実装。非本番の判定は `app()->isProduction()`（`executeWithTransaction()` の updated_resources 返し忘れの検知と同じ）。`testing`・`local`・staging は例外側になる。**（改定: 2026-12-13。本番未リリースのため、人が決定。本番の安全側継続〔(a)〕は廃止し、全環境で常に `LogicException` ＋ BEGIN 済みの全接続の ROLLBACK に統一する。9 節 4 参照）**

**限界（明記）**: 3. の効果の見積もり（約 2 ms / リクエスト。N=3）は 1 台のマシンの値で、別ホストの本番では接続確立が大きくなるため、効果も大きいと思われる（推測。数字は無い）。逆に、シャード数が 2 本だけの運用なら削れるのは 1 本ぶんで、効果は小さい。**入れる前後に、本番相当（DB が別ホスト）の環境で BEGIN の内訳を測ること**を 7.3 に置く。

### 4.2 宣言の形（決定。人が決定。2026-12-09。9 節 5）

属性 `#[TransactionConnections(...)]` のまま確定。「system だけ」の属性は初回から入れない。

**既定は宣言なし**（system＋自分の shard）。例外だけ、UseCase クラスの属性で宣言する（既存の `#[DoesNotReturnUpdatedResources]` と同じ作法。`UseCaseTrait` が `ReflectionClass` で読む）。

| 例外 | 宣言 | 理由・扱い |
| --- | --- | --- |
| Friend / Guild の他 shard への通知 | **宣言しない（BEGIN の対象に入れない）** | 通知は `SendNotificationJob` / `SendGuildNotificationJob`（`afterCommit()`）が、リクエストのトランザクションの外で、受け手の shard へ書く（2 節 h・確認）。リクエストの BEGIN の対象ではなく、現状も対象外。本番は非同期で、テストはキューが sync のため COMMIT の呼び出しの中で走る（計測 2.4）。ただし**ジョブの中の書き込みは flush の検出の対象外**（QueryManager 経由でないため）で、テストの sync 実行でも検出しない（推測）。受け手の接続をリクエストの BEGIN に入れる必要はない |
| COMMIT 中の同期ジョブ | 宣言しない。ただし **BEGIN・COMMIT の順序に制約を置く**（4.5） | `afterCommit()` のコールバックは、BEGIN の集合とは無関係ではなく、Laravel の `DatabaseTransactionsManager` が管理する発火の契機に依存する（4.5） |
| 他プレイヤーの shard へ同期的に書く必要が新しくできた UseCase | 属性で接続の決め方を宣言する（`#[TransactionConnections(...)]`。名前は確定。9 節 5） | 現状 0 本。必要になったら `architecture.md` 7 節の注意（他人のデータが別 shard にある場合は別機能として設計）に従い、設計変更として扱う。宣言は最後の手段 |
| 自分の shard を BEGIN したくない UseCase（system だけに書く） | 属性（例: `#[TransactionScopeSystemOnly]`）。**初回は入れない**（決定。人が決定。2026-12-09。9 節 5） | 効果は自分の shard の接続確立 0.7 ms 前後を省くこと。ただし誤って trx に書くと宣言外の検出が働く。必要性は実装後の実測を見て決める |

### 4.3 認証前の UseCase・sign_up（プレイヤーが BEGIN の時点で不明）

認証前の UseCase（`SignIn`・`RefreshToken`・`TransferByCode`・`TransferByExternalAccount`）は計測で **DML が system だけ**だった（計測 2.2）。sign_up は system に書いたあと、**callback の中で** shard を割り当て、自分の shard に trx を書く（2 節 b）。

扱い（sign_up の行は決定〔人が決定。2026-12-09。9 節 6〕。ほかの行は仮置き）:

| UseCase | BEGIN の対象 | 理由 |
| --- | --- | --- |
| プレイヤー不明の認証前 UseCase（上の 4 本） | system のみ（仮置き） | 根拠は、計測でテストが通った分岐の DML が system だけだったこと（**テストが通らない分岐は見えていない**）。コードの確認は、`TransferByCode` / `TransferByExternalAccount` と `AccountTransferService` が import する Repository が `System` のものだけであること（確認）まで。Contract・イベント経由で trx に触れないことの保証は無い。**trx を書こうとしたら flush で検出される（宣言外）ことが最後の砦**で、QA の `detect`（7.1 PR 1）で洗い出す |
| プレイヤー不明の非 HTTP（`ApiSession` 未設定のコンソール。例: `MigrateVersionsCommand`） | system のみ（仮置き） | `sys_deploy_master` を `setModel()` で更新するだけで、trx は書かない（確認）。自分の shard が無いので、trx を書こうとしたら flush で検出される |
| sign_up | system で BEGIN。自分の shard は **割り当ての直後（`ApiSession::setSysPlayerId()` の後）に、その接続で BEGIN を追加する**（UseCase 側の明示的な呼び出し。`UseCaseTrait` の補助メソッド `beginPlayerShard()`。決定: 人が決定。2026-12-09。9 節 6） | 案 C の遅延 BEGIN を、「sign_up の割り当て直後の 1 か所」に限って使う。それ以外の UseCase で遅延 BEGIN は使わない（3.3 のリスクを避ける）。補助メソッドは、割り当て前に呼ぶと例外にする。**要確認**: 割り当て前に trx を読む処理が無いこと（コードでは `initialGrant->grant()` が割り当ての後） |
| 認証は通るがプレイヤーが決まらない（`ApiSession` が未設定）のに trx へ書く UseCase | 検出で例外（非本番）。実装時に洗い出す | 未洗い出し（要確認） |

TiDB モード（`TidbMode`）は絞り込みの対象外（決定。人が決定。2026-12-09。9 節 9）。（AI の整理: 実装は TiDB では直接書き込みの検査もしない。）常に `shard1` で単一接続。この場合、自分の shard は常に `shard1` で、絞り込みの効果はもともと無い（推測。TiDB 構成の `DB_SHARD_COUNT` は未確認）。

### 4.4 自前のトランザクションを持つ処理

`WalletItemMigrator`（2 節 g）は `DB::connection($connection)->transaction()` を呼ぶ。自分の shard の接続は BEGIN 済みなら入れ子（SAVEPOINT）になる。絞り込みで BEGIN の対象から外れる接続（他 shard）に対して呼ぶ経路が無いことは、**未確認**（`WalletItemMigrator` を呼ぶ `ItemService` はプレイヤー自身の trx を対象とする見込み。実装時に確かめる）。

### 4.5 BEGIN の順序と COMMIT の順序（afterCommit との相互作用）

確認: `DatabaseTransactionsManager::addCallback()`（`api/vendor/laravel/framework/src/Illuminate/Database/DatabaseTransactionsManager.php`）は、`afterCommit()` のコールバックを「保留中（pending）のトランザクション記録の**最後のもの**」、つまり**最後に BEGIN した接続の記録**に付ける。その接続が level 0 へ commit されたときに発火する。保留中の記録が無ければ即時に実行する。

- 現状は、最後に BEGIN するのが最後の shardN で、COMMIT も同じ順で最後の shardN が最後なので、通知ジョブは**全接続の commit 後**に発火する（確認。`resolveActiveConnections()` の順と `runTransaction()` の commit ループ）。
- 絞り込み後、**後追いで BEGIN する経路**（sign_up の `beginPlayerShard()`・4.3、4.1 の宣言外書き込みの安全側の動き〔9 節 4 の (a)〕）があると、後追い BEGIN の**前**に dispatch された `SendNotificationJob` / `SendGuildNotificationJob` は、その時点の最後の記録（先に BEGIN した接続）に付く。後追いの接続の commit より前にジョブが発火しうる（確認。PR 3 のテスト `WriteTransactionScopeNarrowTest` で再現。vendor の `DatabaseTransactionsManager` の読みとも一致）。付く接続は経路で変わる。
  - 認証済みの UseCase: BEGIN は system → 自分の shard の順なので、通知は**自分の shard** の記録に付く。宣言外の安全側 BEGIN（(a)）が flush 時に足されると、その接続の commit は通知の発火より後になりうる。
  - sign_up: system だけで BEGIN し、自分の shard は割り当て後の後追いなので、後追い前に dispatch したものがあれば**system** の記録に付く。ただし sign_up は通知を発行しない（確認: `SignUpUseCase`・`InitialGrantService` に dispatch / event が無い）ので、後追い BEGIN は安全。
- Laravel の `addCallback()` は「dispatch した時点の pending の最後の記録」に付けるので、**commit の並べ方では後から BEGIN した接続にコールバックを付け替えられない**（commit のループが全 BEGIN の後になるのは構造上自明で、これ自体は対策にならない）。効く規則は、後追い BEGIN を**通知の dispatch より前に済ませる**ことだけで、flush 時の宣言外の安全側 BEGIN は必ず dispatch より後になる。
- 規則（決定。人が決定。2026-12-09。9 節 10。(1)〜(4) と (3a) で確定。以下の (3b) は採らなかった案）: (1) BEGIN の順序は `system` → 自分の shard → 宣言した接続（後追いも同じ位置）。(2) **COMMIT は現状どおり system → shard の順を保つ**（行ロックは BEGIN では取らないので BEGIN 順はデッドロックに影響しない）。(3) sign_up の後追い BEGIN は通知を発行しないので許す。**宣言外の接続を後追い BEGIN する安全側（9 節 4 の (a)）は、通知を発行する UseCase では次の二択**: (3a) 通知の発火が最後の commit より前になりうることを許容する（通知ジョブは別トランザクション・別プロセスで受け手の shard に書くだけなので、発行元の commit が全部終わる前に動いても、ロールバックされた操作の通知が出る窓が小さく残るだけ。窓の大きさは未見積もり）。(3b) 通知を発行する UseCase では (a) を使わず例外にする（(b) 相当）。どちらにするかは 9 節 4・10 で、**(3a) に決定**（人が決定。2026-12-09）。(4) ROLLBACK の対象も、後追いで増えた集合にする。

**改定（2026-12-13。本番未リリースのため。人が決定。9 節 4・10 参照）**: 上の (3) の「宣言外の接続を後追い BEGIN する安全側」（9 節 4 の (a)）自体を廃止する。宣言外の書き込みを検出したら、安全側で後追い BEGIN して続行するのではなく、常に `LogicException` で止めて BEGIN 済みの全接続を ROLLBACK する（全環境共通）。したがって (3a)（通知の発火が最後の commit より前になりうることを許容する）も、対象の分岐が無くなるため不要になる。(3b)（安全側を使わず例外にする）が実質そのまま採用の形になる。規則は次のとおり改定する: (1)・(2)・(4) は変更なし。(3) sign_up の**意図した**後追い BEGIN（`beginPlayerShard()`）は、宣言どおりの BEGIN であって「宣言外の書き込み」ではないため、従来どおり残す（通知を発行しないので afterCommit への影響もそのまま無い）。「宣言外の接続」を検出したときの安全側後追い BEGIN の分岐・(3a)/(3b) の二択は、この改定により消滅する。
- ネストした `executeWithTransaction()` はしない。UseCase 以外の呼び出し元は `MigrateVersionsCommand`（`api/app/Console/Commands/Master/MigrateVersionsCommand.php` の 259 行。`UseCaseTrait` を use。`ApiSession` 未設定のコンソール実行で `sys_deploy_master` を更新する。system のみ。確認）だけで、`_BaseBuyUseCase` の 113 行も外側 1 本（`grep` で確認。パッケージ側の `src` も同じ）。BEGIN 集合の管理は 1 回の実行につき 1 回の前提でよい。

## 5. PITR ログ `log_change_trx` の shard1 固定との関係（**人の決定事項。結論は書かない**）

### 5.1 事実（確認。計測 2.4 と一致）

- `LogsChanges` の `queueInsertLog` / `queueUpdateLog` / `queueDeleteLog` が `shardConnection: $this->connection`（既定 `'shard1'`）を渡す。プレイヤーの shard を解決する `getConnection()` は通らない。結果、`log_change_trx` の行と `shard_connection` 列の値は常に `shard1`。
- **実装済み（P1。人が決定。実装 PR 2）**: `LogsChanges` の 3 か所は `shardConnection: $this->getConnection()` を渡すようになった（`_BaseTrxRepository::getConnection()`。`setConnection()` 済みならそれ、なければ `resolveShardConnection() ?? $this->connection`）。業務データと同じ接続に `log_change_trx` が入り、`shard_connection` もその接続名になる。プレイヤー不明（認証前・コンソール）は従来どおり `shard1`。上の「常に `shard1`」は P1 より前の挙動。
- 設計意図の読み取り（推測）: `ShardMapper::resolveLogConnection()` のコメント「ログは対応する trx シャードと同じ DB へ保存する」、`log_action_*` が自分の shard に書かれていること（計測）から、PITR ログも自分の shard に書く意図と読める。経緯の推測は計測 2.4 を参照（シャードが 1 本だった頃の実装が直っていない。未確認）。
- 読む側: `log_change_trx` を読む復旧の実装は見つからない。`docs/archive/pitr_implementation_summary.md` では復旧コマンドは「Phase 2（優先度: 中）で未実装」と読める（確認。チェックボックスが未完了）。実害は顕在化していない可能性が高い（推測）。
- `docs/archive/trx_pitr_synchronized_transaction.md` は、log DB が別 DB だった頃の過去資料（冒頭注記）。現行の仕組みの根拠にはしない。

### 5.2 絞り込みとの関係

絞り込み後に自分の shard が shard2 以降のプレイヤーの書き込みで PITR ログが shard1 へ出ると、**shard1 が BEGIN の対象に無く、自動コミットで確定する**（原子性が崩れる。業務テーブルの更新とログが別々に確定する）。これは宣言外の書き込みとして flush で検出される（検出されなければ、ログだけが先に残る／更新だけが残る不整合になる）。つまり**絞り込みと PITR ログの書き込み先は、必ずどちらかを決めてから入れる**必要がある。

### 5.3 選択肢と影響

| 選択肢 | 内容 | 影響 |
| --- | --- | --- |
| P1: 先に直す（別 PR を先にマージ） | `LogsChanges` の 3 か所を、プレイヤーの shard を解決する `getConnection()` に変える。ログが自分の shard に入る | 絞り込みは素直に入る（PITR ログも自分の shard の BEGIN の中）。**直した瞬間から shard2 以降のプレイヤーのログは新しい shard に出る**。既存の `log_change_trx`（shard1 に、全プレイヤーのログが `shard_connection='shard1'` で入っている）は、そのまま残る（5.4）。BEGIN の絞り込みより前に、書き込み先の変更が先に本番へ出る |
| P2: 絞り込みを先に入れ、PITR ログは shard1 を「宣言した接続」として BEGIN に加える | 自分の shard が shard1 でないときだけ、shard1 を追加する（shard2 以降のプレイヤーは system＋自分＋shard1 の 3 接続になる） | 絞り込み後も shard1 への接続が残る。削減の本数（shard の接続）は、**N=3 で shard2 のプレイヤー: 3 本 → 2 本（削減 1 本・約 1 ms の見積もり）、shard1 のプレイヤー: 3 本 → 1 本（削減 2 本）、テスト既定の N=2 で shard2 のプレイヤー: 2 本 → 2 本（削減 0 本。効果なし）**（推測。1 本 0.9〜1.0 ms の単純な足し算）。P2 の shard1 は 4.5 規則 (1) の「宣言した接続」に含まれ、自分の shard の**後ろ**に BEGIN されるので、afterCommit のコールバックは最後の接続（shard1）に付く。PITR ログの書き込み先は変わらないので、既存データへの影響は無い。shard1 への書き込みが全プレイヤーで集中する現状も変わらない |
| P3: 絞り込みと同時に直す（同じ PR 系列で、直す PR → 絞る PR の順） | 7.1 の分割の PR 2 と 3 を連続して入れる | 運用上の切り替えは P1 と同じ。レビューは別々にできる |
| P4: PITR ログの書き込み先を別の設計にする（専用の接続・非同期など） | 本設計の範囲外 | 同じ原子性（業務テーブルとログの同時確定）を保つ要件との兼ね合いで別の設計が要る。ここでは扱わない |

### 5.4 既存データ・ChangeLog 解決への影響（P1 / P3 の場合。推測を含む）

- 既存の行: すべて shard1 に、`shard_connection = 'shard1'` で入っている。shard2 のプレイヤーの行も `shard_connection` が `shard1`（事実。計測）。復旧側（未実装）が「`shard_connection` の値で復旧対象の shard を決める」設計だと、**過去の shard2 以降のプレイヤーのログは shard1 のスナップショットに対して再生される**ことになり、誤る。復旧を実装する前に直す理由になる。
- 直す時点より前の行の扱い（**旧決定: (a)**。人が決定。2026-12-09。運用文書の置き場は未決）:
  - (a) そのまま残し、「この時刻より前は `shard_connection` の値を信用しない」と運用文書に書く。
  - (b) `sys_player_id` から `sys_sharding_node_player` を引いて `shard_connection` を補正する（UPDATE のバックフィル）。ただし物理的には shard1 に入ったままで、「ログは対応する trx シャードの DB に入る」という前提とは一致しない。
  - (c) 行を自分の shard へ移す（バックフィル＋削除）。量・停止時間は未見積もり。

**改定（2026-12-13。本番未リリースのため。人が決定。9 節 3 参照）**: (a) は採らず、**(c) 寄り（行を正しい shard へ実際に移す）に改定する**。既存の `log_change_trx` の全行について、`sys_player_id` から `sys_sharding_node_player` を引いて本来の shard を特定し、`shard_connection` 列を正しい値（`shard{N}`）に補正し、必要なら行を正しい shard の DB へ移す（バックフィル）。理由: 本番がまだ無く、現状のデータは開発・QA 環境の壊れてもよいデータのため、注意書きで妥協するより実データを正しくするほうがクリーン。この改定により、(a) を前提にしていた「運用文書に注意書きを書く」こと自体が不要になり、「この時刻」の決め方・運用文書の置き場・本番の `trx1` 行の有無確認は、対象が無くなるため**論点として消滅する**。バックフィルの具体的なマイグレーション実装・移行手順・停止時間の見積もりは、別の実装 PR で詰める。
- **実装（#154）**: バックフィルは Artisan コマンド `pitr:backfill-log-shard-connection`（`api/app/Console/Commands/Pitr/BackfillLogShardConnectionCommand.php`）として実装した。各 shard DB の `log_change_trx` をチャンク単位（既定 500 行、`--chunk` で変更可）で走査し、行の `sys_player_id` から `sys_sharding_node_player` → `sys_sharding_node` を引いて本来の shard を求める。本来の shard が今の保存先と同じなら `shard_connection` 列だけ UPDATE、違えば本来の shard の `log_change_trx` へ INSERT した上で元の行を DELETE する（行の移動）。`--dry-run` で実際には書き換えず、補正・移動・スキップの件数と移動元→移動先の内訳だけを出力できる。`sys_player_id` が無い（0以下）・`sys_sharding_node_player` に割り当てが見つからない行は、本来の shard を決められないため移動・補正せずスキップし、件数を報告する（安全側）。行の移動は別々の物理 DB への INSERT と DELETE の 2 ステップで、1 つのトランザクションにまとめられないため、INSERT を `insertOrIgnore` にして UUID 主キーの重複を無視することで、途中で中断しても再実行で安全に完了できるようにした（冪等）。テストは `api/tests/Feature/Console/Pitr/BackfillLogShardConnectionCommandTest.php`。
- **開発 DB の `log_change_trx` には、過去の接続名 `trx1` の行が混在している**（確認。#104 で接続名を `shard{N}` に統一する前の名残。開発 DB で 205 行）。`ShardMapper::resolveLogConnection()` は `^shard(\d+)$` かつ範囲内の名前だけを通すので、`trx1` は弾かれる（復旧側が `shard_connection` をそのまま解決すると失敗する）。**改定（2026-12-13）**: `trx1` の行も、上のバックフィルで正しい `shard{N}` へ統一する（本番に `trx1` の行があるかの確認は、バックフィルで吸収されるため論点として消滅する）。**実装（このPR）**: 上のバックフィルコマンドは `shard_connection` の値を見ず `sys_player_id` から本来の shard を求め直すので、`trx1` などの値も区別なく正しい `shard{N}` へ補正される。
- **P1 の影響範囲（確認）**: `LogsChanges` を使うのは `packages/nexus-core` の `_BaseTrxRepository` だけ。`getConnection()` を上書きするサブクラスは見当たらない（`api` 側が上書きするのは `resolveShardConnection()` のみ）。`NotificationRepositoryAdapter` など他プレイヤーの shard へ書く経路は `DB::connection` を直接使い `LogsChanges` を通らないので、P1 の影響外。
- **範囲外の接続名**: `ShardMapper::resolveLogConnection()` は範囲外の接続名（`DB_SHARD_COUNT` を超える `shardN`）を `Log::error` して捨てる（ログは書かれない）。本番へ出す前に、各 shard に `log_change_trx` があることに加えて、`DB_SHARD_COUNT` が実際の shard 数と一致していることを確かめる（人の確認事項）。
- 実装 PR 2（P1）では、既存の行は触らない（人の決定）。既存データの扱いは旧決定では (a) だった（人が決定。2026-12-09）が、**2026-12-13 の改定でバックフィル（(c) 寄り）に変わった**（上記）。バックフィルの実装は `pitr:backfill-log-shard-connection`（#154。上記参照）。本番へ出す前に、各 shard に `log_change_trx` があること（P1 の後は shard2 以降にもログが入る）を確かめる必要がある（人の決定事項）。
- プレイヤーの shard が移る（シャード移行。`docs/database/sharding_migration_system.md`）場合、移行前後で同じプレイヤーのログが別の shard に分かれる。この文書では未確認。
- `ChangeLog` の解決（`TrxChangeLogger` が `shardConnection` から書き込み先を決める）は、`shardConnection` が正しければ変更不要。不正な接続名は `ShardMapper` が弾く（確認）。
- テスト（確認。P1 の実装時）: `shard1` 固定を前提にしていたのは `WriteTransactionScopeDetectTest`（PITR ログを使った警告の確認）だけで、直した。`TrxChangeLoggerTest`・`ShardMapperTest`・`InAppPurchaseDiamondBalanceServiceTest` などは影響を受けない。新規に `PitrLogOwnShardTest`（shard2 のプレイヤーのログが shard2 に入り shard1 に入らないこと）を足した。

## 6. 楽観ロックについて（範囲外。別の設計として扱う。人が決定。2026-12-09。9 節 7）

人から「楽観ロックを基本にした方が安全で速いのでは」という問いがあった。**この設計（BEGIN の対象の絞り込み）の範囲外**で、別の設計として扱う（決定。人が決定。2026-12-09。9 節 7。(i) Mailbox のバッチとの競合を `player.lock` 側へ寄せる案と (ii) Guild / Chat の楽観ロック化は、それぞれ別の課題として起こす。優先度は別途）。課題を起こす時期は、**今回の絞り込み設計（SA2）が完了した後**に (i)・(ii) それぞれ別途課題を起こすことに決定（改定: 2026-12-13。人が決定。9 節 7）。以下は論点の整理で、結論は押し付けない。

### 6.1 FOR UPDATE の分類（出典: 計測 4.2・4.3。30 か所）

| 区分 | 件数 | 内容 |
| --- | --- | --- |
| (i) プレイヤー自身の trx | 6 | Mailbox の UseCase 4 か所（`trx_mailbox`）と `WalletItemMigrator` 2 か所（`trx_item`・`trx_wallet`） |
| (ii) 共有データ（他プレイヤーと競合しうる） | 23 | `GuildService` 10・`ChatService` 13。すべて system 接続 |
| (iii) その他 | 1 | `mailbox:delete-expired`（バッチ） |

UseCase 単位では 12 本が使い、(i) だけが 4 本（Mailbox）、(ii) を使うのが 8 本（Guild 4・Chat 4）。

### 6.2 論点

- (i) 自分の trx: `player.lock`（Redis。同じプレイヤーの書き込みリクエストを直列にする）があるので、**本人の API どうしの競合には FOR UPDATE は元々不要**で、`architecture.md` 7 節も「本人しか書かない行は行ロックを使わない」としている。Mailbox の 4 か所が FOR UPDATE を使っているのは、`player.lock` の外で走るバッチ（`mailbox:delete-expired`）が同じ行（`is_delete`）を書くため（計測 4.4・確認）。`WalletItemMigrator` も、移行コマンドとの競合が理由と読める（一部確認。`player.lock` との関係は書かれていない）。ただし、バッチを `player.lock` の中に寄せる・書く列を分ける案は、`.claude/architecture.md` 7 節の「他人・外部が書きうる行は全経路で FOR UPDATE」という規約の前提を変えるので、**規約の改訂を伴う**。したがって、(i) は「楽観ロックに替える」より、**バッチ側が `player.lock` の中を通る・バッチが書く列を分ける・バッチを止める運用**など、競合の根を減らす選択肢のほうが先に検討できる（推測。要検討）。
- (ii) 共有データ（Guild / Chat）: 人数の上限・二重所属の判定など「複数のプレイヤーが同じ行を書く」ケースで、楽観ロック（バージョン列＋条件つき UPDATE の影響行数で成否判定）の候補になる。`architecture.md` 7 節も「共用の件数・残高は、原子的な UPDATE で足りる場合がある」と書いている。一方、現行の判定は「ロック後に current read で再判定する」設計で、ギャップロックや複数行の順序（ロック順の規約）に依存している。楽観ロックに替えるなら、判定の再試行・競合時のエラー・デッドロック規約の見直しがまとまって要る。**別の設計課題**。
- BEGIN の絞り込みとの関係: 絞り込み（本設計）は FOR UPDATE の使い方を変えない（2 節 f・system と自分の shard は BEGIN 済みのまま）。楽観ロックに替わっても BEGIN の対象は変わらない。逆に、案 C（遅延 BEGIN）を採ると FOR UPDATE の最初の SQL で BEGIN するフックが要り、FOR UPDATE をやめれば C の難所が一つ減る、という関係はある（C を採る場合の論点）。
- 「速い」かどうか: 楽観ロックは競合が少ないほど待ちが無い利点があるが、競合時の再試行が要る。ギルド・チャットの競合率は未計測（要計測）。

## 7. 実装の分割・テスト・ロールバック

### 7.1 PR の分割（フラグ名・段取りは決定。人が決定。2026-12-09。9 節 8。旧決定: 撤去の時期は PR 4 を本番で一定期間回してから決める〔期間と「問題がない」の見方は未決だった〕。2026-12-13 の改定でこの論点は消滅した。下記参照）

**改定（2026-12-13。本番未リリースのため。人が決定。9 節 8 参照）**: 上の「PR 4 で既定を `narrow` に変える → 本番で一定期間回す → PR 5 でフラグと旧挙動を削除」という 2 段階の段取りを改定し、**PR 4 と PR 5 を 1 本の PR に統合する**。QA で `detect` の警告が出ないことを確認し、洗い出し（7.3）と QA 環境での `narrow` 測定（7.3）が終わったら、その PR で `narrow` の挙動をコードに直接組み込み、`all` ／ `detect` モードと `transaction_scope` 設定・`resolveActiveConnections()` の全 shard 版を同時に削除する。理由: 本番が無いため、本番で様子見する段階的ロールアウトや、環境変数でのロールバック手段（7.4）が不要なため。これに伴い「PR 4 を本番で回す期間」「問題がないの見方」は、論点として消滅する（PR 4 が PR 5 を含むため、その PR がマージされた時点でフラグ自体が無い）。

PR 1（#130）・PR 2（P1。#132）・PR 3（#133）はマージ済み。直接書き込みの検査は #134（実行時）と #135（静的）もマージ済み。PR 4（改定後は PR 5 を含む）以降は未着手。

| PR | 内容 | 挙動 |
| --- | --- | --- |
| 1（**マージ済み。#130**） | フラグ（`config('database.pitr.transaction_scope')`。値 `all` / `detect` / `narrow`。既定 `all`）と、「絞った場合の対象」の計算（自分の shard・宣言の読み取り）。`detect` では **BEGIN は全 shard のまま**、flush で「絞っていたら宣言外になる書き込み」を `Log::warning` で記録するだけ | 変化なし（`all` 既定）。QA で `detect` にして、宣言外の書き込みを洗い出す（テストが通らない分岐の確認） |
| 2（**マージ済み。P1。#132**） | PITR ログの扱い（5 節の決定による。P1 なら `LogsChanges` の 3 か所の修正と既存データの扱い。P2 なら BEGIN の対象に shard1 を足す規則）。P1 で `LogsChanges` の 3 か所を `getConnection()` に変えた。既存の `log_change_trx` の行は触らない（バックフィル・移行コマンドは作らない。既存データの扱いは旧決定では (a)。人が決定。2026-12-09。5.4・9 節 3）。**改定（2026-12-13。人が決定）**: 既存データの扱いはバックフィル（(c) 寄り）に改定した。バックフィルの実装は `pitr:backfill-log-shard-connection`（**実装: #154**。5.4 節参照） | shard2 以降のプレイヤーの PITR ログが、自分の shard の `log_change_trx` に入る（本番へ出ると書き込み先が変わる。5.3・5.4）。`detect` の警告のうち、PITR ログの shard1 固定によるものは出なくなる |
| 3（**マージ済み。#133**） | `narrow` の実装（BEGIN・COMMIT・ROLLBACK を絞った集合で行う。後追い BEGIN で集合が増えたら ROLLBACK の対象も増えた集合にし、COMMIT の順序は現状どおり system → shard に保つ（4.5）。宣言外の検出: 旧決定では**非本番は `LogicException`・本番は `Log::error` ＋ DML の前に、その接続で BEGIN を足して続行**。9 節 4 で決定）。sign_up の `beginPlayerShard()`（4.3）。**改定（2026-12-13。人が決定）**: 宣言外の検出時の本番分岐（安全側の後追い BEGIN）は廃止し、全環境で常に `LogicException` ＋ BEGIN 済み全接続の ROLLBACK に統一する。`UseCaseTrait::handleOutsideWrite()` の本番分岐は別の実装 PR で削除する | フラグを `narrow` にしたときだけ変わる |
| 検査（**マージ済み。#134・#135。挙動・範囲・許可リストは決定。人が決定。2026-12-09。9 節 11〜13**） | 直接書き込みの実行時の検査（`DirectWriteGuard`）と静的な検査（PHPStan ルール）。下の「直接書き込みの検査の実装で分かったこと」 | 既定の挙動は変わらない（`all` 既定。検査は `narrow`・`detect` のときだけ） |
| 4（**改定: 2026-12-13。PR 5 を統合。人が決定**） | 旧決定では「4: 既定を `narrow` に変える（QA で `detect` に宣言外が出なくなってから。その前に QA 環境で `narrow` を切って本番相当の測定をする）」「5: PR 4 を本番で一定期間回してから、フラグと旧挙動を削除」の 2 段階だった（9 節 8）。**改定後は 1 本の PR に統合**: QA で `detect` の警告が出ないことを確認し（7.3）、QA 環境での `narrow` 測定（7.3・9 節 2）が終わったら、同じ PR で `narrow` の挙動をコードに直接組み込み、`all` ／ `detect` モードと `transaction_scope` 設定・`resolveActiveConnections()` の全 shard 版を同時に削除する。`architecture.md` 7 節・`docs/archive/trx_pitr_synchronized_transaction.md` の注記を直す | 既定が `narrow` 相当の挙動に変わり、フラグ自体が無くなる（マージ後は旧挙動に戻せない。7.4） |

（`resolveActiveConnections()` の同名重複の排除（3.1 の付記）は、PR 1 に含めるか独立の PR にするか、どちらでもよい。）

#### PR 1 の実装で分かったこと（確認。#130）

- 設定は `config('database.pitr.transaction_scope')`（環境変数 `PITR_TRANSACTION_SCOPE`）。不正な値・未設定は `all`。（`narrow` は PR 3 で実装。）
- 宣言の属性は `App\Domain\TransactionConnections`（クラスに付ける。名前は確定。9 節 5）。いまは `detect` の監査でだけ読まれる。
- 絞った場合の対象は `UseCaseTrait` が求める（system ＋ `ApiSession` にプレイヤーがいれば自分の shard ＋ 宣言した接続。プレイヤー不明なら system のみ）。`QueryManager::setWriteScopeAudit()` で渡し、**設定する前の状態を返す**ので、`finally` で戻す（QueryManager は scoped。入れ子・再入でも外側の設定に戻る）。
- 警告のログの形式: メッセージ `write_transaction_scope(detect): 絞っていたら BEGIN の対象外になる接続へ書き込みます`、コンテキストは `use_case`（UseCase のクラス名）・`allowed_connections`（絞った場合の対象）・`outside_writes`（接続名 → 「種類:テーブル」の一覧）。flush と通常ログ・PITR ログの書き込みで、それぞれ 1 回ずつ出る。記録するだけで、書き込みも BEGIN も変えない。監査の準備や実行に失敗したときは、別のメッセージ（`write_transaction_scope(detect): ...監査しません` / `...監査をやめます`）で警告を残し、業務は止めない。
- **警告が出る見込み（期待挙動）**: (1) ~~shard2 以降のプレイヤーの PITR ログが shard1 固定で対象外に見える~~ は、PR 2（P1。5 節）で解消した（PITR ログは自分の shard に入る）。(2) sign_up では、BEGIN の時点で自分の shard が不明（system のみが対象）なので、callback 内で割り当てた shard への書き込みが対象外に見える（4.3。PR 3 の `beginPlayerShard()` で解消する）。これらは QA の洗い出しでは既知として除く。


#### PR 3 の実装で分かったこと（確認）

- `UseCaseTrait::runTransaction()` は、`transaction_scope=narrow`（かつ TiDB でない）のとき、BEGIN する接続を `resolveNarrowedConnections()`（system → 自分の shard → 宣言。重複排除済み）にする。BEGIN した接続は `$txConnections` に BEGIN した順で持ち、COMMIT・ROLLBACK はこの集合（後追い BEGIN で増えた分を含む）を同じ順で行う。`all`・`detect`・TiDB は従来どおり（`resolveActiveConnections()` の同名重複もそのまま。重複排除は独立 PR）。BEGIN の途中で失敗したときは、BEGIN 済みの分を ROLLBACK してから伝える（全モード共通の追加）。
- 宣言外の検出は PR 1 の監査（`QueryManager::auditOperations()` など）を再利用する。`setWriteScopeAudit()` に `$onOutside`（Closure）を足し、渡されたときは警告ではなくそれを DML の前に呼ぶ。narrow では突き合わせの失敗も握らず伝える（握ると対象外への書き込みが自動コミットで確定するため）。実装時点（PR 3）の `UseCaseTrait::handleOutsideWrite()` は、**非本番は `LogicException`（`runTransaction()` の catch が BEGIN 済みの全接続を ROLLBACK。DML は 1 本も出ない）、本番は `Log::error`（`use_case`・`begun_connections`・`outside_writes`）＋ `beginAdditionalConnection()`** をしていた（9 節 4 の旧決定）。後追いの接続は `QueryManagerInterface::allowWriteScopeConnection()` で監査の対象に加わり、同じ接続への次の書き込みで再び呼ばれない。**改定（2026-12-13。本番未リリースのため。人が決定）**: 本番分岐（`Log::error` ＋ `beginAdditionalConnection()` による継続）は廃止し、全環境で常に `LogicException` ＋ BEGIN 済み全接続の ROLLBACK に統一する。`beginAdditionalConnection()` 相当のロジックと `allowWriteScopeConnection()` の後追い許可は、この改定により不要になる。`UseCaseTrait::handleOutsideWrite()` と `App\Persistence\DirectWriteGuard`（#134）の本番分岐の削除は、別の実装 PR で行う。
- `beginPlayerShard()`（`UseCaseTrait` の `protected`）は、narrow のとき割り当て済みの自分の shard を BEGIN に足す（すでに BEGIN 済みなら何もしない。narrow でなければ何もしない）。`ApiSession` にプレイヤーが無いときは `LogicException`。`SignUpUseCase` は `ApiSession::setSysPlayerId()` の直後に呼ぶ。sign_up の通知（`dispatch` / イベント）は無い（確認）ので、後追い BEGIN は afterCommit に影響しない。
- 後追い BEGIN と afterCommit（4.5 の再現。テスト `WriteTransactionScopeNarrowTest`）: dispatch した `afterCommit` のジョブは、dispatch 時点で最後に BEGIN した接続の commit の中で発火する（`TransactionCommitted` イベントはコールバックの後に出る）。(i) 宣言外の接続を後追い BEGIN する前に dispatch すると、ジョブは自分の shard の commit で発火し、後追いの shard の commit より前になる（(3a)）。(ii) 宣言した接続（callback より前に BEGIN 済み）なら最後の接続の commit で発火する。**改定（2026-12-13）**: (i) の「宣言外の接続を後追い BEGIN する」分岐自体が廃止されるため、(3a) の状況（宣言外の安全側後追い BEGIN と通知発火の前後関係）は消滅する。(ii)（宣言した接続・sign_up の意図した後追い BEGIN）は引き続き成立する。
- テストで BEGIN の集合を見る方法: 外側の `DatabaseTransactions` が全接続をラップするので `transactionLevel()` では見えず、BEGIN は SAVEPOINT になり `DB::listen` にも出ない。Laravel の `TransactionBeginning` / `TransactionCommitted` / `TransactionRolledBack` イベント（入れ子でも発火）で、BEGIN・COMMIT・ROLLBACK した接続名と順序を記録した。実 DB で START TRANSACTION か SAVEPOINT かは見えない。
- TiDB は `narrow` でも `all` と同じ動き（決定。人が決定。2026-12-09。9 節 9）。
- FOR UPDATE の確認: shard（trx）の `selectXxxForUpdate` の呼び出しは Mailbox の UseCase 4 本（`Lock` / `Open` / `Receive` / `ReceiveAll`。ApiSession のプレイヤー = 自分の shard）と `DeleteExpiredCommand`（コンソール。`executeWithTransaction()` ではなく行ごとの自前トランザクション）、`WalletItemMigrator`（`DB::connection($connection)->transaction()` の自前トランザクション）だけで、他の shard を対象にする経路は見つからなかった。残りは system 接続。`narrow` の全テストでも `LogicException` は出なかった。**確かめていない範囲**: `WalletItemMigrator` を呼ぶ `ItemService` の `sysPlayerId` が常に ApiSession のプレイヤーか（自前トランザクションなので `LogicException` にはならないが、別 shard なら外側と別の確定になる。4.4）。
- `narrow` で全テストを流した結果（`PITR_TRANSACTION_SCOPE=narrow`）: 落ちたのは `PitrLogOwnShardTest` の 2 件だけ。プレイヤー不明で `setConnection('shard1' / 'shard2')` した Repository を `executeWithTransaction()` で流すテストで、4.3 のとおり「コンソールは system のみ → shard への書き込みは宣言外」になった。実装の誤りではなく、テストが全 shard の BEGIN を前提にしていた。テストの UseCase に `#[TransactionConnections('shard1', 'shard2')]` を付けて直した（本物の `DeleteExpiredCommand` は `executeWithTransaction()` を使わないので影響しない）。

#### 直接書き込みの検査の実装で分かったこと（#134・#135。どちらもマージ済み。範囲・許可リスト・本番と非本番の差は決定。人が決定。2026-12-09。9 節 11〜13）

`QueryManager` を通らない書き込み（`DB::table()` など。3.2 の限界 (1)）への手当てとして、実行時と静的の 2 つの検査を実装した。内容はコードと PR で確認した。挙動の選び方（例外にするか・本番でどうするか・ルールの範囲）は、実装時は AI の既定案だったが、2026-12-09 に人が現状のまま許容すると決めた（9 節 11〜13）。

**実行時の検査（#134。確認）**

- `App\Persistence\DirectWriteGuard`。`DB::listen` で書き込み SQL（先頭の動詞が insert / replace / update / delete）を見る。対象の接続は system と shard だけ（master・admin は見ない）。SELECT・SAVEPOINT・BEGIN / COMMIT・`DB::pretend()` 中は数えない。
- `narrow`: 「BEGIN した接続の集合（後追い BEGIN を含む、そのときの実際の集合）」に無い system・shard への書き込みを違反とする。
  - 実装時点（#134）: 非本番は SQL 実行**後**に `LogicException`。`runTransaction()` の catch が BEGIN 済みの全接続を ROLLBACK する。ただし**違反の SQL 自体は BEGIN 外の自動コミットで、例外の時点で既に確定している可能性がある**（SQL の実行後に検出するため、ROLLBACK では戻らない見込み。確定の有無そのものは実 DB では確かめていない）。本番は `Log::error` のみ。**後追い BEGIN はしない**（SQL 実行後なので間に合わない）。
  - **改定（2026-12-13。本番未リリースのため。人が決定。9 節 4・13 参照）**: 本番と非本番の差を廃止し、**本番か非本番かに関わらず常に SQL 実行後に `LogicException`**（`runTransaction()` の catch が BEGIN 済みの全接続を ROLLBACK）に統一する。本番の `Log::error` のみで継続する分岐は廃止する。`App\Persistence\DirectWriteGuard` の本番分岐の削除は別の実装 PR で行う。
- `detect`: 絞っていたら対象外になる接続への書き込みを `Log::warning`（枠ごとに 1 回）。判定の準備（`resolveNarrowedConnections()`）に失敗したら、業務を止めず検査をやめる。
- `all`（既定）と TiDB の `narrow` は何もしない。
- COMMIT のコールバック（`afterCommit` の sync ジョブなど）の中の書き込みは、検査を止めて通す。`afterRollBack` のコールバックは対象のまま。
- `QueryManager` 経由の書き込み（`flush()` / `execAllLogs()` / `execPurchaseQuery()`）は、既存の write scope の監査が DML の前に見ているので、二重に数えない（`QueryManagerInterface::isExecutingBatch()` を追加）。
- **食い違い（旧決定: 現状を許容する。人が決定。2026-12-09。9 節 13）**: 9 節 4 の旧決定 (a) は QueryManager 経由の宣言外書き込みを「本番は `Log::error` ＋ DML の前に BEGIN を足して続行」としていた。直接書き込みは SQL 実行後の検出なので、同じ (a) にならず、本番は `Log::error` のみ（9 節 4 の (c) 相当）。非本番は例外だが、例外にした時点で違反の SQL は確定している可能性があり、QueryManager 経由の「DML が 1 本も出ない」例外とは意味が違う。**改定（2026-12-13）**: 9 節 4 自体が全環境で例外に統一されたため、この「QueryManager 経由との差」は、直接書き込みが SQL 実行後の検出であるために残る差（検出のタイミングの違い・確定している可能性がある点）だけになる。本番と非本番で挙動が違うという差分は解消した。
- 3.2 の限界 (1)（直書きは検出できない）は、この検査（#134）で SQL 実行後に検出できるようになった（ただし防げない）。

**静的な検査（#135。確認）**

- PHPStan ルール `NoDirectDatabaseWriteInDomainRule`。UseCase / Service / Support の直接書き込み（`DB::table()`・`DB::connection()`・`DB::transaction()`、Model の静的な insert など、Builder の update / delete / increment など）を禁じる。`DB::table()` と `DB::connection()` は**読み取りだけの使用も禁じる**（読み取りだけの `PlayerShardLocatorService` が許可リストに入っているのはこのため）。対象は `app/Domain/<コンテキスト>/{UseCases,Services,Support}` と `packages/nexus-*/src/{UseCases,Services}`。
- 許可リスト `ALLOWED_CLASSES`（理由つき）は `ShardAssignmentService`・`PlayerShardLocatorService`・`WalletItemMigrator` の 3 件（決定: 現状の理由で許可する。人が決定。2026-12-09。9 節 12）。
- **範囲（決定: 現状の広さでよい。人が決定。2026-12-09。9 節 11）**: 当初の 7.2 の記述は「`DB::connection()` を直接使っていないこと（許可リスト）」だった。ルールは `DB::table()`（読み取りだけの使用を含む）と書き込み系の Model・Builder の呼び出しも対象で、当初より広い。7.2 をこの広さに更新した。

**限界（推測を含む）**: どちらも「洗い切った」ことの証明にはならない。実行時の検査は実際に通った経路だけ、静的な検査は Domain の UseCase / Service / Support だけを見る（対象は `app/Domain/<コンテキスト>/{UseCases,Services,Support}` と `packages/nexus-*/src/{UseCases,Services}`。`Repositories/` と `Console/` は対象外。ルールのコメントと `isTargetFile()` で確認）。テストの外側の `DatabaseTransactions` が全接続をラップする下で、実行時の検査がどう見えるかは未確認。

### 7.2 テスト方針

- **既存テストが通ること**: `php artisan test` の全体（計測時点で 3146 件成功・1 件スキップ。`make test-quiet`）。`phpunit.xml` は `DB_SHARD_COUNT=2` に固定されているので、`narrow` でも「自分が shard2 のプレイヤー」の経路が通る（shard3 は通らない）。
- **宣言外の書き込みの検出テスト（新規）**:
  - 自分の shard 以外へ書く UseCase（テスト用の無名クラス）が、`narrow` で `LogicException` になること。DML が 1 本も出ていないこと（DB の中身が変わらないこと）まで確かめる。
  - 宣言した接続へ書く UseCase は例外にならないこと。
  - 旧決定では本番相当の環境判定では例外にならず `Log::error`（`executeReadOnly()` の既存テストと同じ作り）だったが、**改定（2026-12-13）により本番・非本番の差を無くし、本番相当の環境でも例外（`LogicException`）になることを確かめる**（9 節 4 参照）。
  - PITR ログ: shard2 のプレイヤーの書き込みで、`narrow` でも原子的に確定する（5 節の決定どおり）。ロールバック時にログも残らない。
  - sign_up: `narrow` で割り当て後の shard に trx が書かれ、失敗時に `sys_player` も trx も残らない。
  - 絞った対象に FOR UPDATE を使う UseCase（Mailbox・Guild・Chat）が従来どおり動くこと。
- **後追い BEGIN と afterCommit の相互作用（新規）**: (1) 通知を発行する UseCase で、宣言外の接続を足す前に dispatch したジョブの発火時点（どの接続の commit で発火したか）を記録して、挙動を固定する（保証ではなく、4.5 の (3a)/(3b) のどちらにしたかの回帰）。(2) 通知なしの sign_up で、後追い BEGIN を含む commit・rollBack が全接続で正しく終わること。観測は、外側の `DatabaseTransactions` が全接続をラップしキューが sync であるため、`DB::listen` と `afterCommit` の発火時点の記録で行う（方法は実装時に決める。要確認）。
- **プレイヤー不明のコンソール実行（新規）**: `ApiSession` 未設定で `executeWithTransaction()` を呼ぶ `MigrateVersionsCommand` が、`narrow` で system のみ BEGIN して従来どおり動くこと（自分の shard を引こうとして例外にならないこと）。
- **他 shard を読む・ロックする UseCase が無いこと（確認事項）**: `narrow` で他 shard の trx を `selectXxxForUpdate` する経路があれば `LogicException` になる（3.2）。外側の `DatabaseTransactions` が全接続をラップするため、テストでは `transactionLevel()` が 0 にならず**この例外はテストでは見えない**。実装時に、FOR UPDATE を呼ぶ全 UseCase の接続を一覧し（現状は自分の shard か system のみの見込み）、`detect` の QA で確かめる。
- **BEGIN の対象そのものを観測するテスト**: テストは外側の `DatabaseTransactions` が全接続をラップしているので、`transactionLevel()` の絶対値では見えない（計測 6 節。BEGIN が SAVEPOINT になる）。`DB::listen` で、callback の間に自分の shard 以外へ START TRANSACTION / SAVEPOINT が出ていないことを確かめる、など観測の仕方は実装時に決める（要確認）。
- **静的な検査（範囲は決定。人が決定。2026-12-09。9 節 11）**: ルールの対象は、`DB::table()`・`DB::connection()` の使用（読み取りだけも禁じる）と、書き込み系の Model・Builder の呼び出し。当初の想定は `DB::connection()` の直接使用だけを architecture テストで見る形だった。**実装は PHPStan ルール `NoDirectDatabaseWriteInDomainRule`（PR #135。マージ済み）**で、対象は上の想定より広い（許可リストは 3 件。上の「直接書き込みの検査の実装で分かったこと」）。範囲と許可リストは、この広さ・3 件で決定（人が決定。2026-12-09。9 節 11・12）。直接書き込みが検出をすり抜けることへの手当て。
- **QA（`detect`）**: テストが通らない分岐の宣言外の書き込みを、`Log::warning` で洗い出す。

### 7.3 本番相当の測定（入れる前後）

計測 7 節 6. の「DB が別ホストの環境での BEGIN の内訳」を測り、`all` と `narrow` の差を実測する。**決定: 本番相当（DB が別ホスト）の測定は、QA 環境で `narrow` を切って測る。PR 4（既定を `narrow` にする。改定後は PR 5 を含む）の前に行う**（人が決定。2026-12-09。9 節 2）。測るのは api-latency の書き込みシナリオ（計測と同じ。AI の整理。仮置き）。結果は PR に載せる（AI の整理。仮置き）。QA の具体的な手順は未決。

**測定結果の判断基準（改定: 2026-12-13。本番未リリースのため。人が決定。9 節 2 参照）**: 数値の閾値は事前に決めない。QA 環境での `all` と `narrow` の測定結果をそのまま PR に記載し、人がその場で判断する。「結果が小さければ案 A に留める判断もありうる」という元の論点は、具体的な判断基準として未決だったが、この改定で「事前に基準を決めない」こと自体が決定事項になった。

#### PR 4（既定を `narrow` に変える）の前に洗う項目（QA の `detect`・コード確認）

- **`narrow` でも、`QueryManager` の検出（DML の前）では見えない書き込みがある。** 3.2 の限界 (1) の直書きは、実行時の検査（#134）で SQL 実行後に `Log::warning` / `Log::error` / 例外として見えるようになった（挙動は決定。9 節 13）だが、防げず、`narrow` では、違反の SQL は自動コミットで確定している可能性がある（`detect` は全 shard を BEGIN 済みなので自動コミットにならない。実 DB では確かめていない）。以下は、検査が入る前の整理。`DB::table()` や Eloquent の直書き、`afterCommit` のジョブ内の書き込みは、宣言外の shard へ出ても検出されず、BEGIN 外の自動コミットになる（原子性が崩れる）。テストの外側の `DatabaseTransactions` が全接続をラップするので、テストでも見えない。
- 確認した範囲（PR 3 時点）: `RewardTrackMilestoneRepositoryAdapter` の直接書き込みは自分の shard、Chat 系は system。通知ジョブ（`SendNotificationJob` など）は受け手の shard へ書くが、`afterCommit` でリクエストのトランザクションの外のため対象外（4.2）。`DB::connection()` を直接使う全箇所を洗い切ってはいない（7.2 の静的な検査〔許可リスト〕は PR #135 でマージ済み）。
- PR 4 の前にやること: (1) `app/Domain`・`app/Repositories` の `DB::connection()` / `DB::table()` / Eloquent 直書きを洗い、書き込み先が system か自分の shard であることを確かめる。他プレイヤーの shard へ書くものは、`#[TransactionConnections]` で宣言するか、トランザクション外の処理として扱う。(2) QA を `detect` で回し、`write_transaction_scope(detect)` の警告が出ないことを確かめる。(3) QA 環境で `narrow` を切って測る（7.3。決定。9 節 2）。(4) 既存の `log_change_trx` は旧決定では (a)（そのまま残し、運用文書に書く。`trx1` の行〔旧接続名〕も書く）だった（人が決定。2026-12-09。9 節 3）。**改定（2026-12-13。人が決定。9 節 3 参照）**: バックフィル（(c) 寄り。`trx1` の行も含めて正しい `shard{N}` へ補正・移す）に変わった。これにより「運用文書の置き場」「この時刻の決め方」「本番に `trx1` の行があるか」は、対象が無くなるため論点として消滅する。
- 直接書き込みの検査（#134 の実行時・#135 の静的）で (1) の一部は機械的に見られるようになる（静的は許可リスト外の直接書き込みの有無、実行時は通った経路の違反）。ただし**洗い切りの代わりにはならない**（実行時は通らない分岐を見ず、静的は対象のクラスだけ。許可リストの 3 件は人の確認が要る）。

（AI の整理: 上の (2)(3)(4) と 9 節 12 の許可リスト 3 件の承認で、PR 4 の前の項目のうち、決定が要るものは揃った。(1) の洗い出しと QA の `detect` の結果は未実施で、これから確かめる。）

### 7.4 ロールバック手段

旧決定（9 節 8。2026-12-09）では、「PR 4 までは、フラグ `transaction_scope` を `all` にすれば旧挙動に戻る（コードの再デプロイなしで、環境変数の変更と再起動のみ）」「PR 5（フラグ削除）以降は戻せない」という前提だった。

**改定（2026-12-13。本番未リリースのため。人が決定。7.1・9 節 8 参照）**: PR 4 と PR 5 を 1 本の PR に統合したため、「PR 4 までは `transaction_scope=all` で戻せる」という前提は成立しなくなる（PR 4 が PR 5 を含むため、その PR がマージされた時点でフラグ自体が無い）。ロールバック手段は次のとおり改定する。

- **マージ前**: PR を取り下げれば旧挙動（`all` 既定）のまま。
- **マージ後**: フラグによる切り替えはできない。コードの再デプロイ（revert）でのみ戻せる。

5.4 の PITR ログ修正（P1）をフラグ化するかどうかの未決事項（旧 9 節 3）も、**改定 B（5.4）によりデータ自体をバックフィルで直す方針に変わったため、論点として消滅する**。

## 8. この文書を書くときに見つけたこと（計測・既存文書との食い違い）

- 計測 2.4 の「`shardConnection: $this->connection` が 41・72・101 行」「`_BaseTrxRepository` の既定 `'shard1'`」は、コードと一致した（確認）。
- `.claude/architecture.md` 7 節の「課金（`_BaseBuyUseCase`）のように別の仕組みでトランザクションを持つものは個別」は、現状のコードと食い違う（`_BaseBuyUseCase` は 113 行で `executeWithTransaction()` を呼ぶ。確認）。**PR 3 で直した**（architecture.md 7 節）。
- sign_up は **callback の中で自分の shard が決まる**（確認）。計測 7 節 1.（「system＋プレイヤー自身の shard にする」）は、この UseCase の存在に触れていない。「BEGIN の前に自分の shard が分かる」という前提が、sign_up では成り立たない（4.3）。
- `UseCaseTrait` の docblock の流れの説明（「sys, trx, log を同時に」「通常ログをトランザクション外で実行（コミット後）」の 5 番）は、現在の実装（通常ログも同一トランザクション内）と食い違う（確認）。**PR 3 で直した**（`UseCaseTrait::executeWithTransaction()` の docblock）。

## 9. 人に決めてほしいこと

1. **案の選択**: **決定: 案 B で進める**（人が決定。2026-12-08）。案 A（現状維持。重複排除だけやる）・案 C は採らない。

以下は、人が 2026-12-09 に決めた分を各項目に「決定」として記録した。「決定」と書いてあるのは人の決定のとおりだけで、補足は「AI の整理」と明記する。2026-12-13 に、本番未リリースという事実を踏まえて一部の決定を上書き改定した（各項目に「改定」として明記）。決定事項ではなく実施すべきタスクとして残るものは、末尾の「残るタスク」に一覧する。

2. **効果の確認を先にやるか**: **決定: 本番相当（DB が別ホスト）の測定は、QA 環境で `narrow` を切って測る。PR 4（既定を `narrow` にする。改定後は PR 5 を含む）の前に行う**（人が決定。2026-12-09）。測った結果が小さければ案 A に留める判断もありうる、という元の論点は、決定の文面には含まれていなかった（AI の整理。判断の基準は未決だった）。**改定（2026-12-13。本番未リリースのため。人が決定）**: 数値の閾値は事前に決めない。QA 環境での `all` と `narrow` の測定結果をそのまま PR に記載し、人がその場で判断する（7.3 参照）。
3. **PITR ログ（5 節）**: P1（先に直す）は実装済み（PR 2。#132。5.1）。**旧決定: 既存の `log_change_trx` の扱い（5.4）は (a) そのまま残し、運用文書に書く**（人が決定。2026-12-09）。`trx1` の行（旧接続名）も運用文書に書く。(a) の選択肢の説明は 5.4（「この時刻より前は `shard_connection` の値を信用しない」。「この時刻」の決め方は未決だった）。本番に `trx1` の行があるかは未確認のまま。運用文書の置き場は未決だった。PITR ログの修正をフラグで戻せるようにするかは、2026-12-09 の決定に含まれていなかった（未決。7.4）。**改定（2026-12-13。本番未リリースのため。人が決定）**: (a) ではなく、**選択肢 (c) 寄り（行を正しい shard へ実際に移す）を採用する**。既存の `log_change_trx` の全行（`trx1` の行を含む）について、`sys_player_id` から `sys_sharding_node_player` を引いて本来の shard を特定し、`shard_connection` 列を正しい値（`shard{N}`）に補正し、必要なら行を正しい shard の DB へ移す（バックフィル）。理由: 本番がまだ無く、現状のデータは開発・QA 環境の壊れてもよいデータのため、注意書きで妥協するより実データを正しくするほうがクリーン。これにより「運用文書に注意書きを書く」こと自体が不要になり、「この時刻」の決め方・運用文書の置き場・本番の `trx1` 行の有無確認・フラグで戻せるようにするかは、**すべて論点として消滅する**（対象が無くなるため「残るタスク」からも削除）。バックフィルの具体的なマイグレーション実装・移行手順・停止時間の見積もりは、別の実装 PR で詰める。
4. **宣言外の書き込みの挙動**: **旧決定: 非本番は `LogicException`（例外）、本番は (a)**（人が決定。2026-12-08。7.1 の PR 3 の元の形のとおり。非本番は `app()->isProduction()` が false の環境で、`testing`・`local`・staging が例外側）。実装済み（PR 3）。選択肢（本番の挙動）: 本番で検出したとき、(a) `Log::error` ＋ DML の前にその接続で BEGIN を足して続行（安全側。業務は止めない）、(b) 例外にして止める（厳格。誤りに気づきやすい）、(c) `executeReadOnly()` と同じく `Log::error` のみ（BEGIN は足さない）。(c) は原子性が崩れうるので非推奨。通知を発行する UseCase で (a) の安全側 BEGIN が通知の発火より後になる点は、旧決定では **(3a) 許容に決定**していた（10 の決定。人が決定。2026-12-09）。**改定（2026-12-13。本番未リリースのため。人が決定）**: 本番がまだ稼働していないため「本番の業務を止めたくない」という前提自体が無く、**本番か非本番かに関わらず、宣言外の書き込みを検出したら常に例外（`LogicException`）で止め、BEGIN 済みの全接続を ROLLBACK する**（全環境で (b) 相当に統一）。本番向けの「安全側で継続する」挙動（`beginAdditionalConnection()` 相当のロジック、`allowWriteScopeConnection()` の後追い許可）は廃止する。これに伴い、9 節 10（BEGIN・COMMIT の順序規則）の (3) の「宣言外の接続を後追い BEGIN する安全側」の分岐と (3a)（通知の発火が最後の commit より前になりうることを許容する）は不要になる（4.5・9 節 10 参照）。sign_up の意図した `beginPlayerShard()`（4.3・9 節 6）は「宣言外」ではなく「宣言どおりの後追い BEGIN」なので廃止対象ではなく、従来どおり残す。影響するコード（`UseCaseTrait::handleOutsideWrite()`、`App\Persistence\DirectWriteGuard`〔#134〕の本番分岐）は、別の実装 PR で本番分岐を削除し例外に統一する。
5. **宣言の名前・形**: **決定: 属性 `#[TransactionConnections(...)]` のまま確定。「system だけ」の属性は初回から入れない**（人が決定。2026-12-09）。
6. **sign_up の自分の shard の BEGIN**: **決定: 割り当て直後の明示呼び出し（`beginPlayerShard()`）でよい**（人が決定。2026-12-09）。
7. **楽観ロック（6 節）**: **決定: この設計と切り離して別の設計として扱う。(i) Mailbox のバッチとの競合を `player.lock` 側へ寄せる案と (ii) Guild / Chat の楽観ロック化は、それぞれ別の課題として起こす（優先度は別途）**（人が決定。2026-12-09）。課題を起こす時期は未決だったが、**改定（2026-12-13。人が決定）: 今回の絞り込み設計（SA2）が完了した後に、(i)・(ii) それぞれ別途課題を起こす**（6 節参照）。
8. **フラグの名前・既定・撤去の時期**: **旧決定: `transaction_scope`（`all` / `detect` / `narrow`）、PR 4 で既定を `narrow`、PR 5 で撤去、の段取りでよい。撤去の時期は、PR 4 を本番で一定期間回してから決める**（人が決定。2026-12-09）。期間と「問題がない」の見方は未決だった。**改定（2026-12-13。本番未リリースのため。人が決定）**: PR 4 と PR 5 を 1 本の PR に統合する。QA で `detect` の警告が出ないことを確認し、洗い出し（7.3）と QA 環境での `narrow` 測定（7.3）が終わったら、その PR で `narrow` の挙動をコードに直接組み込み、`all`／`detect` モードと `transaction_scope` 設定・`resolveActiveConnections()` の全 shard 版を同時に削除する。理由: 本番が無いため、本番で様子見する段階的ロールアウトや、環境変数でのロールバック手段（7.4）が不要。これに伴い「PR 4 を本番で回す期間」「問題がないの見方」は論点として消滅する（7.1・7.4 参照）。
9. **TiDB モード**: **決定: 絞り込みの対象外でよい**（人が決定。2026-12-09）。（AI の整理: 実装は TiDB では直接書き込みの検査もしない。）
10. **BEGIN・COMMIT の順序規則（4.5）**: **旧決定: (1)〜(4) と (3a) で確定**（人が決定。2026-12-09）。(1) BEGIN は system → 自分の shard → 宣言した接続、(2) COMMIT は system → shard、(3) sign_up の後追い BEGIN は許す、宣言外の安全側 BEGIN の通知が最後の commit より前に発火しうることを許容する（(3a)）、(4) ROLLBACK は後追いで増えた集合。**改定（2026-12-13。本番未リリースのため。人が決定。4 の改定に伴う）**: 項目 4 の改定により「宣言外の接続を後追い BEGIN する安全側」自体が廃止されるため、(3) の該当分岐と (3a) は不要になり削除する。規則は (1)・(2)・(4) は変更なし、(3) は「sign_up の**意図した**後追い BEGIN（`beginPlayerShard()`）のみ許す」に改める（4.5 参照）。
11. **静的な検査（#135）のルールの範囲**: **決定: 現状の広さでよい**（読み取りだけの `DB::table()`・`DB::connection()` も禁じ、書き込み系の Model・Builder も対象）（人が決定。2026-12-09）。7.2 をこの広さに更新した。
12. **静的な検査の許可リスト**: **決定: `ShardAssignmentService`・`PlayerShardLocatorService`・`WalletItemMigrator` の 3 件を、現状の理由で許可する**（人が決定。2026-12-09）。
13. **実行時の検査（#134）の、非本番と本番の差**: **旧決定: 現状を許容する**（人が決定。2026-12-09）。非本番は SQL 実行後に `LogicException`、本番は `Log::error` のみで後追い BEGIN はしない。QueryManager 経由の宣言外書き込みとの差は、検出のタイミング（DML の前か後か）の違いとして残す。**改定（2026-12-13。本番未リリースのため。人が決定。4 の改定に伴う）**: 項目 4 と同じ理由で、本番と非本番の差を廃止し、本番か非本番かに関わらず常に SQL 実行後に `LogicException` に統一する（`DirectWriteGuard` の本番分岐を別の実装 PR で削除）。QueryManager 経由との「検出のタイミング（DML の前か後か）の違い」自体は、直接書き込みの性質上の差として残る。

### 残るタスク

2026-12-13 の改定（本番未リリースを踏まえた上書き改定）により、以下は決定事項として解消した: 運用文書の置き場、本番の `trx1` の行の有無、PR 4 を本番で回す期間と「問題がない」の見方、PITR ログの修正をフラグで戻せるようにするか、別設計の課題化の時期・優先度、測定結果の判断基準（改定D。9 節 2）。詳細は上記 9 節の各項目・5.4・7.1・7.3・7.4 を参照。

ただし、元の「残る未決」の「測定の手順」の論点は、本当は 2 つを束ねていた: ①QA での `narrow` 測定の具体的な手順・結果の載せ先、②結果が小さかったときの判断の基準。改定D（9 節 2）で解消したのは②（閾値を設けず人が PR で判断する）だけで、①はどの改定にも触れられておらず、未解消のまま残る（7.3 本文の「QA の具体的な手順は未決。」のとおり）。

決定事項ではなく、これから実施すべきタスクとして残るのは次の 2 件だった。

| 項目 | 内容 |
| --- | --- |
| 洗い出しの実施 | 7.3 の PR 4 の前の項目 (1)・(2)（`DB::connection()` などの洗い出しと、QA の `detect` で警告が出ないことの確認）。**完了（2026-12-14）**: `app/Domain`・`app/Repositories`・`app/Console`配下を確認し、宣言外の shard へ書く直接書き込みは見つからなかった。許可リスト 3 件（`ShardAssignmentService`・`PlayerShardLocatorService`・`WalletItemMigrator`）もいずれも正当（system のみ・読み取り専用・自分の shard のみ）と確認した。`detect`モード自体は改定Cにより削除済みのため、(2)の`detect`確認は実施していない（モード自体が無い） |
| QA での `narrow` 測定の具体的な手順・結果の載せ先 | 7.3 で「QA 環境で `narrow` を切って測る」こと・「結果は PR に載せる」ことは決定しているが、測定の具体的な手順（実施者・環境準備など）と結果の載せ先は未決のまま（7.3 本文参照）。**改定（2026-12-14。人が決定）**: 既に `narrow` 固定で実装・マージ済み（#152）のため、測定結果で判断を変える機会（「問題があれば `all` に留める」等）は無くなっている。実際の QA/ステージング環境（DB が別ホスト）が用意できたときに、別タスクとして計測する。SA2 自体はこの時点で実質完了とする |
