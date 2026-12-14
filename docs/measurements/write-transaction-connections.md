# 書き込みトランザクションの接続の計測

| 項目 | 内容 |
| --- | --- |
| 計測日 | 2026-12-08 |
| コミット | `7eab1a96`（main） |
| 置き場所 | `docs/measurements/`。既存の docs は直下に平置きか `docs/design/` だけで、計測結果の置き場の取り決めが無いため、新設した |

`executeWithTransaction()` が書き込みのたびに全シャードで BEGIN / COMMIT する現状のコストと、書き込みが実際に出る接続を計測し、実測した数字と事実をまとめる。
**この文書は結論を出さない**（判断は「次に判断すること」に列挙した）。コードは変えていない（計測用の一時コードは作業後に戻した）。

## 要点（数字）

| 項目 | 結果 |
| --- | --- |
| 実際に BEGIN される接続 | 7 エントリだが**物理 4 本**（system＋shard1〜3）。`shardN` と log 用の接続は同名で同じ接続のため、2 回目の BEGIN は SAVEPOINT になる（(B) 参照） |
| (A) 他プレイヤーや自分以外の shard の**業務テーブル**へのトランザクション内の DML | UseCase 44 本（テストで通った分）のうち **0 本**。全窓（コミットした 1026 窓）で 0 件 |
| (A) 自分の shard 以外の shard へ出た DML | PITR ログ（`log_change_trx`）だけ。**常に shard1** へ書かれる。自分が shard2 のプレイヤーだと他 shard 扱いになる。該当 UseCase は **16 / 44**（テストのコミットした窓のうち 389 窓。自分が shard2 の窓すべて）。窓と行の数え方は 2.4。**テストの窓の比率は本番の負荷の比ではない**（サインアップが 648 窓で全体の半数超を占める。テストのプレイヤーの shard も偏る） |
| (A) 他 shard への DML（COMMIT 中の同期ジョブ） | テストでは Friend / Guild の通知 5 本で出る（`trx_notification`。受け手の shard）。本番はキュー（Redis）で非同期のため、リクエストのトランザクションの外（未計測） |
| (A) BEGIN したが DML が出なかった接続の割合（開発 N=3・実 HTTP・書き込み 5 API） | 物理 4 本のうち、`account/transfer_code/issue`・`chat/group/create`・`notification/read_all` は **3 本（75%）**、`notification/read`（対象行なし）は 4 本（100%）、`auth/login`（Home）は平均 3.91 本（98%） |
| (A) テスト（N=2、物理 3 本）での同じ割合 | UseCase 44 本の平均 **58.6%**（UseCase ごとの平均を単純平均）。DML のある接続の組は「sys だけ」24 本・「自分の shard だけ」14 本・「sys と自分の shard」6 本 |
| (B) BEGIN 全体（実 HTTP、N=3） | 平均 2.84 ms（p95 3.13 ms）。内訳は接続確立 2.23 ms（78%）・START TRANSACTION 0.36 ms（13%・4 本）・SAVEPOINT 0.25 ms（9%・3 本）。接続確立は shard の 3 本（1 本あたり 0.71〜0.79 ms）だけで、system は BEGIN 前に接続済み |
| (B) 接続は毎リクエスト新しく張られるか | 張られる。実 HTTP で shard の接続は 260 / 260 リクエストとも BEGIN の時点で未接続。サーバー側の `Connections` 累計も 34 リクエストで各シャード +34（自分が属さない shard3 も）。同一リクエスト内では接続を使い回す（同名の 2 回目は接続済み） |
| (B) COMMIT 全体（実 HTTP、N=3） | 平均 1.40 ms（p95 3.71 ms）。書き込みのない接続の COMMIT は約 0.13 ms、同名 2 回目（入れ子）は約 0.01 ms。system に書き込みがあった窓の system の COMMIT は平均 2.15 ms（書き込みなしは 0.15 ms）。p95 の 3.71 ms は、この system の書き込み有無（約 2.15 ms か 0.15 ms）の二峰によるブレで、1 つの分布の裾ではない |
| (C) FOR UPDATE（`api/app`・`packages/*/src` の呼び出し箇所） | 30 か所: (i) 自分の trx 6・(ii) 共有データ 23・(iii) その他 1。UseCase 単位では 12 本が使い、(i) だけが 4 本（Mailbox）・(ii) を使うのが 8 本（Guild 4・Chat 4） |
| (D) `hasPlayerData` | 書き込み経路では**呼ばれない**。呼び元は `findNodeNoHoldingData` だけで、それを呼ぶのはコンソールコマンド `AssignPlayersCommand` のみ |

## 1 測定条件

| 項目 | 値 |
| --- | --- |
| マシン | Apple M4（10 コア・メモリ 32 GB）の Mac。Docker Desktop 29.2.1（Docker に割り当て: CPU 10・メモリ約 15.6 GB） |
| 構成 | 全コンテナが同一ホスト上（api-php・api-web・db-system・db-shard1〜3・db-master・redis）。DB は同じ Docker ネットワーク内で、ネットワーク遅延はほぼ 0 |
| ソフトウェア | PHP 8.5.13・Laravel 13.44.1・DB は `select version()` が `26.7.0` を返す MySQL 互換サーバー（イメージ名 `mysql:26.7`）。PHP-FPM（永続接続は未設定。`PDO::ATTR_PERSISTENT` は使っていない） |
| コミット | `7eab1a96`（main の最新。#127 の直後）。計測用の一時コードは入れて戻した |
| シャード数 | 開発・実 HTTP・(B) は `DB_SHARD_COUNT=3`（物理 4 本）。テストは `phpunit.xml` が `DB_SHARD_COUNT=2` に固定（物理 3 本） |
| (A) テスト | `php artisan test` の全体（3146 件成功・1 件スキップ）を 1 回流し、`executeWithTransaction` の窓（BEGIN から COMMIT 完了まで）を 1151 件記録。UseCase の窓 1143（コミット 1026・ロールバック 117）、`MigrateVersionsCommand` の窓 6、テスト内の無名クラスの窓 2。計測は計 3 回流した（記録項目を足すため）。数字は最後の回 |
| (A) 実 HTTP | `api-latency` の書き込みシナリオ（`.claude/skills/api-latency/scenarios/write.json`）を 50 回＋ウォームアップ 3 回。窓 266 件（1 回目を除く 260 件で (B) を集計） |
| (B) 単体 | api コンテナ内の PHP スクリプトで、7 本の接続を `resolveActiveConnections()` と同じ順に開いて `hrtime` で測った。30 回＋1 回目（ウォームアップ）を除外 |
| 注意 | 1 台のマシンの 1 回分。別のマシン・本番の構成（DB が別ホスト）の数字とは比べない。ネットワークを挟むと接続確立・往復はこの数字より大きくなる |

## 2 (A) 実際に DML が出た接続

### 2.1 見方

- 窓 = `runTransaction()` の BEGIN 直前から全接続の COMMIT 完了まで。窓の中の `DB::listen` で、接続名・SQL の種別（INSERT / UPDATE / DELETE / SELECT / SELECT FOR UPDATE）を記録した。
- 「DML」は INSERT / UPDATE / DELETE / REPLACE。`log_change_trx`（PITR ログ）と `log_action_*` も DML に数える。
- 「自分の shard」はリクエストのプレイヤーの割り当て（`sys_sharding_node_player`）から、窓ごとに引き直した接続名。sign_up は窓の中で作ったプレイヤーの割り当て。認証前の UseCase（SignIn・RefreshToken・TransferByCode・TransferByExternalAccount）はプレイヤーが不明のため、自分の shard は判定できない（DML は system だけだった）。
- 接続の組の表記: `sys` = system、`own` = プレイヤー自身の shard、`他shard(PITRログのみ)` = 自分以外の shard に `log_change_trx` だけが書かれた。`他shard(業務)` は 1 件も出なかった。
- 「空振り」= その窓で BEGIN された物理接続のうち、DML が 1 本も出なかった接続の数（テストは物理 3 本）。BEGIN したのに SELECT だけだった接続も含む。
- テストのプレイヤーは shard1 と shard2 に混ざる。テストの DML の件数や割合は、UseCase の本番での負荷の比率ではない。

### 2.2 UseCase 別（テスト、N=2）

「コミット / ロールバック」は窓の数。ロールバックした窓は DML の集計に入れていない。「他 shard の PITR ログ」は、コミットした窓のうち自分の shard 以外へ `log_change_trx` が書かれた窓の数。「COMMIT 中の他 shard の DML」は、COMMIT の呼び出しの中（afterCommit の同期ジョブ）で自分の shard 以外へ DML が出た窓の数。

| UseCase | コミット / ロールバック | DML が出た接続の組（窓数） | 他 shard の PITR ログ | COMMIT 中の他 shard の DML | 空振り接続（物理 3 本中） |
| --- | --- | --- | --- | --- | --- |
| Agreement/Consent | 3 / 2 | own ×2<br>他shard(PITRログのみ) + own ×1 | 1/3 | 0 | 1〜2（平均 1.67） |
| Auth/IssueTransferCode | 9 / 0 | sys ×9 | 0/9 | 0 | 2〜2（平均 2.00） |
| Auth/LinkExternalAccount | 6 / 2 | sys ×5<br>(DML なし) ×1 | 0/6 | 0 | 2〜3（平均 2.17） |
| Auth/RefreshToken | 10 / 14 | sys ×10 | 0/10 | 0 | 2〜2（平均 2.00） |
| Auth/SignIn | 15 / 26 | sys ×12<br>(DML なし) ×3 | 0/15 | 0 | 2〜3（平均 2.20） |
| Auth/SignUp | 641 / 7 | sys + own ×317<br>sys + 他shard(PITRログのみ) + own ×315<br>sys ×9 | 315/641 | 0 | 0〜2（平均 0.52） |
| Auth/TransferByCode | 9 / 4 | sys ×9 | 0/9 | 0 | 2〜2（平均 2.00） |
| Auth/TransferByExternalAccount | 2 / 1 | sys ×2 | 0/2 | 0 | 2〜2（平均 2.00） |
| Auth/UnlinkExternalAccount | 1 / 1 | sys ×1 | 0/1 | 0 | 2〜2（平均 2.00） |
| Chat/ChangeRole | 2 / 3 | sys ×2 | 0/2 | 0 | 2〜2（平均 2.00） |
| Chat/CreateGroup | 16 / 0 | sys ×16 | 0/16 | 0 | 2〜2（平均 2.00） |
| Chat/DeleteMessage | 1 / 1 | sys ×1 | 0/1 | 0 | 2〜2（平均 2.00） |
| Chat/FriendRoom | 10 / 0 | sys ×9<br>(DML なし) ×1 | 0/10 | 0 | 2〜3（平均 2.10） |
| Chat/GuildRoom | 未計測 | 未計測（テストはギルド未加入のエラーまでで、トランザクションに入らない） | - | - | - |
| Chat/Invite | 16 / 3 | sys ×16 | 0/16 | 0 | 2〜2（平均 2.00） |
| Chat/Kick | 3 / 1 | sys ×3 | 0/3 | 0 | 2〜2（平均 2.00） |
| Chat/LeaveGroup | 3 / 0 | sys ×3 | 0/3 | 0 | 2〜2（平均 2.00） |
| Chat/SendMessage | 3 / 1 | sys ×3 | 0/3 | 0 | 2〜2（平均 2.00） |
| Equipment/LevelUp | 6 / 0 | own ×5<br>他shard(PITRログのみ) + own ×1 | 1/6 | 0 | 1〜2（平均 1.83） |
| Friend/ApplyAccept | 4 / 0 | sys ×4 | 0/4 | 4/4 | 2〜2（平均 2.00） |
| Friend/ApplyReject | 1 / 0 | sys ×1 | 0/1 | 0 | 2〜2（平均 2.00） |
| Friend/ApplySend | 9 / 1 | sys ×9 | 0/9 | 9/9 | 2〜2（平均 2.00） |
| Friend/Delete | 1 / 0 | sys ×1 | 0/1 | 0 | 2〜2（平均 2.00） |
| Gacha/Draw | 5 / 4 | own ×4<br>他shard(PITRログのみ) + own ×1 | 1/5 | 0 | 1〜2（平均 1.80） |
| Guild/ApplyAccept | 9 / 6 | sys ×9 | 0/9 | 7/9 | 2〜2（平均 2.00） |
| Guild/ApplyReject | 4 / 1 | sys ×4 | 0/4 | 4/4 | 2〜2（平均 2.00） |
| Guild/ApplySend | 19 / 0 | sys ×19 | 0/19 | 16/19 | 2〜2（平均 2.00） |
| Guild/Create | 22 / 1 | sys ×22 | 0/22 | 0 | 2〜2（平均 2.00） |
| Guild/Leave | 3 / 2 | sys ×3 | 0/3 | 0 | 2〜2（平均 2.00） |
| InAppPurchase/BuyDiamond | 5 / 0 | sys + own ×3<br>他shard(PITRログのみ) + own ×1<br>sys + 他shard(PITRログのみ) + own ×1 | 2/5 | 0 | 0〜1（平均 0.80） |
| InAppPurchase/BuyPack | 9 / 1 | sys + own ×9 | 0/9 | 0 | 1〜1（平均 1.00） |
| InAppPurchase/BuyPass | 1 / 0 | sys + own ×1 | 0/1 | 0 | 1〜1（平均 1.00） |
| Item/UseItem | 6 / 0 | own ×3<br>sys + own ×2<br>他shard(PITRログのみ) + own ×1 | 1/6 | 0 | 1〜2（平均 1.50） |
| Login/Home | 98 / 0 | sys + 他shard(PITRログのみ) + own ×34<br>sys + own ×33<br>sys ×18<br>(DML なし) ×13 | 34/98 | 0 | 0〜3（平均 1.10） |
| LoginBonus/Receive | 10 / 0 | 他shard(PITRログのみ) + own ×6<br>own ×4 | 6/10 | 0 | 1〜2（平均 1.40） |
| Mailbox/Lock | 3 / 3 | 他shard(PITRログのみ) + own ×2<br>own ×1 | 2/3 | 0 | 1〜2（平均 1.33） |
| Mailbox/Open | 2 / 1 | own ×1<br>他shard(PITRログのみ) + own ×1 | 1/2 | 0 | 1〜2（平均 1.50） |
| Mailbox/Receive | 11 / 10 | own ×6<br>他shard(PITRログのみ) + own ×5 | 5/11 | 0 | 1〜2（平均 1.55） |
| Mailbox/ReceiveAll | 17 / 6 | own ×10<br>他shard(PITRログのみ) + own ×7 | 7/17 | 0 | 1〜2（平均 1.59） |
| Mission/Receive | 2 / 4 | own ×1<br>他shard(PITRログのみ) + own ×1 | 1/2 | 0 | 1〜2（平均 1.50） |
| Notification/Read | 4 / 0 | own ×2<br>(DML なし) ×2 | 0/4 | 0 | 2〜3（平均 2.50） |
| Notification/ReadAll | 3 / 0 | own ×3 | 0/3 | 0 | 2〜2（平均 2.00） |
| RewardTrack/ReceiveMilestone | 4 / 3 | 他shard(PITRログのみ) + own ×2<br>own ×2 | 2/4 | 0 | 1〜2（平均 1.50） |
| Trade/Exchange | 6 / 8 | 他shard(PITRログのみ) + own ×5<br>own ×1 | 5/6 | 0 | 1〜2（平均 1.17） |
| Unit/LevelUp | 12 / 0 | own ×7<br>他shard(PITRログのみ) + own ×5 | 5/12 | 0 | 1〜2（平均 1.58） |

UseCase 45 本（`grep -rn "executeWithTransaction(" api/app/Domain` で 43 ファイル。`_BaseBuyUseCase` を継ぐ 3 本を数えて 45 クラス）のうち、**44 本を計測し、`Chat/GuildRoom` は未計測**（テストはギルド未加入のエラーでトランザクションに入る前に終わる）。ほかに UseCase ではない呼び出し元として `MigrateVersionsCommand`（6 窓。system だけに DML）がある。計測した UseCase の中でも、テストが通していない分岐（エラー以外の経路など）の DML は出ていない可能性がある。

### 2.3 実 HTTP（開発 N=3、物理 4 本）

`write.json` の 5 API（50 回＋ウォームアップ 3 回）。プレイヤーは 1 人で、この実行では **shard2** に割り当てられた（割り当てはサインアップのたびに決まる）。

| API（UseCase） | 窓 | DML が出た接続 | 空振り接続（物理 4 本中・平均） | SQL が 1 本も出なかった接続（平均） |
| --- | --- | --- | --- | --- |
| `notification/read_all`（Notification/ReadAll） | 53 | 自分の shard（shard2）だけ（53） | 3.00（75%） | 3.00 |
| `notification/read`（Notification/Read） | 53 | なし（対象の通知がなく UPDATE が出ない） | 4.00（100%） | 3.00（残る 1 本は SELECT のみ） |
| `auth/login`（Login/Home） | 53 | なし 50・system だけ 2・system と shard2（自分）と shard1（PITR ログ）1（初回） | 3.91（98%） | 2.92 |
| `chat/group/create`（Chat/CreateGroup） | 53 | system だけ（53） | 3.00（75%） | 3.00 |
| `account/transfer_code/issue`（Auth/IssueTransferCode） | 53 | system だけ（53） | 3.00（75%） | 3.00 |

窓の数が 53 なのは、ウォームアップ 3 回を含むため。サインアップ 1 窓（system・shard2・shard1 に DML）も記録した。プレイヤーが shard2 のため、PITR ログ（`log_change_trx`）が shard1 へ出る窓が 2 件（サインアップと `auth/login` の初回）あった。

### 2.4 クロスシャード書き込みの確認結果

- **トランザクション内の他 shard の業務テーブルへの DML は、計測した 44 UseCase で 0 件。** 自分の trx は自分の shard、共有データ（guild・chat・friend など）は system に入る。
- **PITR ログだけは自分の shard に書かれない。** テストで `log_change_trx` へ INSERT した行は 803 行（行の数。窓ではない）で、すべて shard1 の接続だった。内訳は、自分が shard1 の窓の行が 414、自分が shard2 の窓の行が 389。窓の数では 389 窓（自分が shard2 でコミットした窓。1 窓に `log_change_trx` の INSERT 文が 1 回のため、窓の数と行の数が一致した。UseCase 別の表の「他 shard の PITR ログ」は窓の数）。
  - 確認済みの事実（コード）: `packages/nexus-core/src/Pitr/Traits/LogsChanges.php` の 41・72・101 行が `shardConnection: $this->connection` を渡す。`$this->connection` は `packages/nexus-core/src/Repositories/Shard/_BaseTrxRepository.php:41` の既定値 `'shard1'`。接続名を引く `getConnection()`（プレイヤーの割り当てを解決する）は通らず、どの Repository も上書きしない。`TrxChangeLogger.php:37` が `ShardMapper::resolveLogConnection('shard1')` で shard1 を得て、:99 で書く。`shard_connection` 列の値も `'shard1'` になる。
  - 設計意図の読み取り: `ShardMapper.php:24` のコメント「ログは対応するtrxシャードと同じDBへ保存する」、サーバーの `CLAUDE.md` の DB 構成、`log_action_*` が自分の shard に書かれていること（テストで 152 行すべて自分の shard）から、PITR ログも「自分の shard」に書く意図と読める。**コード上は設計意図と食い違う可能性が高い。** 経緯は推測で、シャードが 1 本だった頃の実装が、動的 shard 化の後も直っていないと思われる（未確認）。
  - 実害: `log_change_trx` を読む復旧側の実装は `api`・`packages` に見当たらない（`tool` の `PlayerHistoryController` が読むのは別のテーブル）。そのため実害は顕在化していない可能性が高い（未確認）。
- **COMMIT 中の同期ジョブ（テストのみ）**: Friend の ApplySend・ApplyAccept、Guild の ApplySend・ApplyAccept・ApplyReject は、通知（`SendNotificationJob`、`afterCommit()`）を発行する。テストはキューが `sync` のため、COMMIT の呼び出しの中で `trx_notification` が受け手の shard に書かれる（DML 40 件が受け手の shard〔送り手とは別〕、5 件が送り手と同じ shard）。本番は `QUEUE_CONNECTION=redis` で、`api-queue` が別プロセスで書く。リクエストの BEGIN の対象ではなく、受け手の shard へ直接書く（`NotificationRepositoryAdapter` が `ApiSession::resolveConnectionNameForPlayer()` で接続を引く）。本番相当の非同期の経路は計測していない。
- 他プレイヤーの shard へ同期的に書く UseCase は、トランザクションの窓の中では確認できなかった（上の通知は窓の外のジョブ）。静的な調査（コード）と一致する。ただし未計測の `Chat/GuildRoom` と、テストが通していない分岐は確かめていない。
- master 接続への DML は窓の中で 0 件（master は BEGIN の対象でもない）。

## 3 (B) BEGIN の内訳

### 3.1 前提（コードの事実）

`resolveActiveConnections()` は `[system, shard1, shard1, shard2, shard2, shard3, shard3]`（7 エントリ）を返す。`DB::connection()` は名前ごとに同じインスタンスを返すので、物理接続は 4 本。
同名の 2 回目の `beginTransaction()` は、Laravel が `SAVEPOINT trans2` を発行する（接続確立も START TRANSACTION も起きない）。COMMIT は同名の 1 回目が SQL なしで入れ子の段数を減らすだけで、2 回目が実際の COMMIT になる（記録した `transactionLevel()` は 2 回目の COMMIT 前に 1、1 回目の前に 2）。

### 3.2 実 HTTP（N=3、5 API 合算 260 リクエスト）

BEGIN の直前に接続済みだったか（lazy = 未接続）、接続確立（`getPdo()` の初回）、START TRANSACTION または SAVEPOINT、の平均（ms）。

| 順 | 接続 | BEGIN 前に未接続 | 接続確立 | START TRANSACTION / SAVEPOINT |
| --- | --- | --- | --- | --- |
| 1 | system | 0 / 260 | 0 | 0.108（START TRANSACTION） |
| 2 | shard1 | 260 / 260 | 0.788 | 0.086（START TRANSACTION） |
| 3 | shard1（log 用・同名） | 0 / 260 | 0 | 0.089（SAVEPOINT） |
| 4 | shard2 | 260 / 260 | 0.732 | 0.085（START TRANSACTION） |
| 5 | shard2（同名） | 0 / 260 | 0 | 0.082（SAVEPOINT） |
| 6 | shard3 | 260 / 260 | 0.706 | 0.082（START TRANSACTION） |
| 7 | shard3（同名） | 0 / 260 | 0 | 0.081（SAVEPOINT） |
| 合計 | - | - | 2.23 | 0.61（START TRANSACTION 0.36＋SAVEPOINT 0.25） |

BEGIN 全体は平均 2.84 ms（p95 3.13 ms）。system の接続は、認証など BEGIN より前の処理で既に張られている。shard の接続は、プレイヤー自身の shard も BEGIN の時点では未接続で、BEGIN が最初の接続になる。

### 3.3 単体（api コンテナ内スクリプト、N=3、30 回）

| 条件 | 接続確立（1 本） | START TRANSACTION（1 本） | SAVEPOINT（1 本） | BEGIN 全体（平均 / p95） | COMMIT 全体（平均 / p95） |
| --- | --- | --- | --- | --- | --- |
| cold（毎回接続を閉じる＝新規リクエスト相当） | system 0.574・shard1 0.570・shard2 0.574・shard3 0.605 | 0.080〜0.085 | 0.080〜0.082 | 3.05 / 3.22 ms | 0.49 / 0.53 ms |
| warm（接続済みの状態から BEGIN） | 0（接続済み） | 0.079〜0.084 | 0.079〜0.084 | 0.61 / 0.64 ms | 0.47 / 0.51 ms |

参考値（接続済みの `SELECT 1` の往復、1 本あたり平均）: 0.17〜0.22 ms。素の `new PDO(...)`（Laravel の後処理なし）: 0.37〜0.59 ms。

- cold の接続確立（約 0.57 ms）は、素の PDO 接続（0.37〜0.59 ms）に Laravel が接続後に流す設定の往復を足した大きさ。実 HTTP の接続確立（0.71〜0.79 ms）は、これより 0.15〜0.2 ms 大きい。
- 「接続確立が BEGIN の主因」という仮説: 実 HTTP の BEGIN 全体 2.84 ms のうち 2.23 ms（78%）が接続確立。単体でも cold 3.05 ms と warm 0.61 ms の差（2.44 ms）が接続確立にあたる。**#127 の「1 シャードあたり BEGIN 約 1.1 ms」（印の間隔からの推定）は、接続確立 0.7〜0.8 ms＋START TRANSACTION 0.09 ms＋SAVEPOINT 0.09 ms ≒ 0.9〜1.0 ms に近い。** 差の 0.1〜0.2 ms の原因は未確認（印の間隔には BEGIN 以外の処理が含まれうる）。
- サーバー側の確認: cold の 31 回の反復で、各 DB サーバーの `Connections`（累計）が 31 増え（反復ごとに新しい接続）、`Threads_connected` は前後とも 2（反復後に閉じる）。warm は増分 0。

### 3.4 接続は毎リクエスト新しく張られるか

- PHP-FPM で永続接続を使っていない（`config/database.php` に `PDO::ATTR_PERSISTENT` なし）。リクエストごとに PHP のプロセス状態が作り直される。
- 実 HTTP で、BEGIN の時点で shard の接続は 260 / 260 リクエストとも未接続だった。
- サーバー側の確認: `read_all` を 33 回（ウォームアップ込み）＋サインアップ 1 回の計 34 リクエストを流したところ、`Connections` 累計は system・shard1・shard2・shard3 のすべてで +34（プレイヤーが属さない shard3 も +34。サーバーの確認に使った接続 1 本を除く）。
- 同一リクエスト内では、`DB::connection($name)` が同じインスタンスを返すため、BEGIN で張った接続は後続の SQL・COMMIT で使い回される（同名の 2 回目の BEGIN は接続確立 0）。

### 3.5 COMMIT の内訳（実 HTTP、N=3）

| 種類 | 平均（ms） | 備考 |
| --- | --- | --- |
| shard の実際の COMMIT（外側。DML なしを含む） | 0.134 | 728 回は自分の接続に DML がない |
| 同名 2 回目の入れ子の COMMIT | 0.011 | SQL なし（段数を減らすだけ） |
| system の COMMIT（system に DML あり） | 2.15 | 106 窓 |
| system の COMMIT（system に DML なし） | 0.145 | 154 窓 |
| 全接続の COMMIT 合計 | 1.40（p95 3.71） | 5 API 合算 |

system の COMMIT に書き込みがあるときだけ約 2 ms かかるのは、書き込みの永続化（redo のフラッシュ）が主と推測される（未確認）。shard の「DML あり」の COMMIT（52 件、平均 0.111 ms）は、`read_all` の UPDATE が既読済みで行が変わらなかった窓が中心のため、書き込み付きの COMMIT のコストとしては読めない。

## 4 (C) FOR UPDATE の使われ方

### 4.1 範囲

`grep -rn "ForUpdate\|lockForUpdate" api/app packages --include='*.php'` は 208 行。内訳は、`packages/*/vendor`（Laravel 本体）58・テスト 66（`packages/nexus-chat/tests`・`packages/nexus-guild/tests`）・本体のコード 84。本体の 84 行のうち、コメント・インターフェース・Repository の中継を除いて、**ロックを使う側の呼び出し箇所**を数えた（以下の 30 か所）。ロックの実体（`lockForUpdate()` を呼ぶ箇所）は 7 か所: `_BaseSysRepository::selectForUpdate`・`_BaseTrxRepository::selectForUpdate`（`api/app/Repositories/Shard/`）・`ChatRoomRepositoryAdapter`（1）・`ChatRoomMemberRepositoryAdapter`（2）・`WalletItemMigrator`（2）。

### 4.2 分類（呼び出し箇所 30 か所）

| 区分 | 件数 | 呼び出し元と対象 |
| --- | --- | --- |
| (i) プレイヤー自身の trx | 6 | Mailbox の UseCase 4 か所（Receive・Open・Lock・ReceiveAll。`trx_mailbox` の自分の行。ReceiveAll は ID 昇順のループ内）。`WalletItemMigrator` 2 か所（`trx_item`・`trx_wallet` の自分の行。`DB::transaction` の独自のトランザクションで、`ItemService` 経由で UseCase の中からも呼ばれる） |
| (ii) 共有データ（他プレイヤーと競合しうる） | 23 | `GuildService`（10 か所。`sys_guild`・`sys_guild_member`・`sys_guild_apply`・`sys_player`）、`ChatService`（13 か所。`sys_chat_room`・`sys_chat_room_member`）。すべて system 接続 |
| (iii) その他 | 1 | `mailbox:delete-expired`（`DeleteExpiredCommand`。バッチが全プレイヤーの `trx_mailbox` を走査して 1 行ずつロック） |

テストでの実測（窓の中の `SELECT ... FOR UPDATE`）も同じ分類: (ii) は system のみ（`sys_guild`・`sys_guild_member`・`sys_guild_apply`・`sys_player`・`sys_chat_room`・`sys_chat_room_member`）、(i) は shard の `trx_mailbox`（4 UseCase）と `trx_item`（`Trade/Exchange` 内の `WalletItemMigrator` 経由 1 件）。`sys_friend` には FOR UPDATE がない（Friend の UseCase は FOR UPDATE を使わない）。

### 4.3 UseCase 単位

| 区分 | UseCase 数 | UseCase |
| --- | --- | --- |
| (i) だけを使う | 4 | Mailbox の Receive・ReceiveAll・Open・Lock |
| (ii) を使う | 8 | Guild の Create・ApplyAccept・ApplyReject・Leave、Chat の Invite・Kick・LeaveGroup・ChangeRole |
| (i) と (ii) の両方 | 0 | - |
| FOR UPDATE を使わない | 33 | 上記以外（45 本中） |

`WalletItemMigrator` は `ItemService` を使う UseCase（item の消費・付与）から呼ばれうる。実測では `Trade/Exchange` で 1 件出た。ほかの UseCase が通る経路かは調べていない。

### 4.4 (i) で「player.lock があるのに FOR UPDATE が要る理由」

| 呼び出し | 理由がコメントやコードから読めるか |
| --- | --- |
| Mailbox の 4 UseCase | **読める。** `TrxMailboxRepository::selectByIdForUpdate` のコメントと `OpenUseCase` の「バッチ（player.lock の外）との競合を避けるため FOR UPDATE で読む」。`trx_mailbox` の `is_protected`・`is_delete` は、本人の API と、`player.lock` の外で走るバッチ `mailbox:delete-expired` の両方が書く。書く側が全員この行を押さえてから読み直す |
| `WalletItemMigrator` | **一部読める。** 「読み出してからロックを取るまでに消えた／論理削除された」「金額はトランザクション内で読み直す」とあり、同じ行を一括移行コマンド（`wallet:migrate-items`）と遅延移行が触る前提と読める。`player.lock` との関係は書かれていない |
| (iii) `DeleteExpiredCommand` | 読める（上と同じ。バッチ側の理由） |

`player.lock` は `LockPlayerRequest`（Redis のロック）が、同じプレイヤーの書き込みリクエスト（GET 以外）を直列にする。`LoginBonus/ReceiveUseCase` のコメントにも「自分の trx・log しか触らないので、行ロックは使わない」とある。つまり、自分の trx だけの書き込みで FOR UPDATE を使うのは、`player.lock` の外から同じ行を書く経路（バッチ）がある Mailbox だけだった。

### 4.5 `assertInTransactionForLock` との関係

`_BaseSysRepository::selectForUpdate` と `_BaseTrxRepository::selectForUpdate` は、接続の `transactionLevel() === 0` なら `LogicException` を投げる（`_BaseRepository::assertInTransactionForLock`）。つまり、**FOR UPDATE を使う接続には、その接続の BEGIN が先に要る。** (ii) は system、(i) は自分の shard の接続。BEGIN を一部の接続に絞る場合、FOR UPDATE を使う UseCase の対象接続（上記）が BEGIN の対象に残っている必要がある。

## 5 (D) `PlayerShardLocatorService::hasPlayerData`

- `hasPlayerData` の呼び出し元は `findNodeNoHoldingData` だけ（`api/app/Domain/Sharding/Services/PlayerShardLocatorService.php`）。
- `findNodeNoHoldingData` の呼び出し元は `AssignPlayersCommand`（`api/app/Console/Commands/Sharding/AssignPlayersCommand.php`。既存プレイヤーの割り当て用のコンソールコマンド）だけ。
- UseCase・Service・Controller・ミドルウェアなど、**書き込み経路（HTTP リクエスト）からは呼ばれない**。プレイヤーの shard はリクエストごとに `sys_sharding_node_player`（Redis に 1 時間キャッシュ）で引かれる（`ApiSession::resolveConnectionNameForPlayer`）。

## 6 限界と未計測

- **未計測の UseCase**: `Chat/GuildRoom`（テストがトランザクションに入る前に終わる）。
- 計測したのはテストと `write.json` の 5 API が通った経路だけ。通っていない分岐の DML、本番のデータ量・同時実行は未計測。テストのデータ（プレイヤー数・shard の割り当て）は、実環境の分布を表さない。
- 実 HTTP で通したのは 5 API。残りの UseCase の窓の個別の BEGIN の時間は、(B) の単体（全 UseCase で同じ形）で代表させている。
- テストでの BEGIN / COMMIT の時間は記録したが、テストは全接続が外側の `DatabaseTransactions`（テスト用の外側のトランザクション）に入っていて、BEGIN が SAVEPOINT になるため、時間の分析に使っていない。時間の数字は実 HTTP と単体のみ。
- ネットワークを挟まない 1 台の環境の数字。本番相当（DB が別ホスト・複数 AZ など）の接続確立・往復は大きくなり、BEGIN の接続確立の割合や絶対値が変わる。
- 開発の `DB_SHARD_COUNT=3` の数字。シャード数が増えると、BEGIN の接続は増える（接続確立 0.7〜0.8 ms＋START TRANSACTION 0.09 ms＋SAVEPOINT 0.09 ms を 1 シャードあたり足す、という単純な見積もりは、この文書では検証していない）。
- 実 HTTP のプレイヤーは 1 人（shard2）。shard3 のプレイヤーの窓は、実 HTTP でもテスト（N=2）でも確認していない（PITR ログは同じく shard1 に出る見込みだが未確認）。
- 本番相当の非同期ジョブ（`api-queue` が書く通知）の接続・時間は未計測。
- `api-trace` の書き込みトレースは取っていない（実 HTTP は窓の接続・SQL の種別・BEGIN/COMMIT の時間を直接記録したため）。
- COMMIT 時間の差（system に書き込みがあるとき 約 2 ms）の理由（redo のフラッシュ）は推測。
- PITR ログが常に shard1 に書かれる点の設計意図は、コメントと他の `log_*` の書き込み先からの読み取り（2.4）で、`docs/archive/trx_pitr_synchronized_transaction.md` などの設計資料との突き合わせはしていない。

## 7 次に判断すること

結論は出していない。この文書の数字をもとに、人が決めること。

1. **BEGIN の対象をどう決めるか**: 対象を「system＋プレイヤー自身の shard」にする、DML が出る接続だけにする（遅延 BEGIN）、などの案がある。どれにするかは未決。判断に効く事実: 他 shard の業務テーブルへのトランザクション内 DML は 0 件（(A)）・FOR UPDATE は対象の接続に BEGIN が必要（(C) 4.5）。
2. **PITR ログ（`log_change_trx`）の書き込み先**: 現状は常に shard1（(A) 2.4）。**コード上は設計意図と食い違う可能性が高い。別の課題として扱う**（BEGIN の対象の判断とは切り離して直すか決める）。ただし、BEGIN の対象を絞る案を採る場合は、PITR ログの書き込み先に BEGIN が要ることに注意する。
3. **削れる分の見積もり**: BEGIN 全体 2.84 ms のうち、接続確立 2.23 ms は shard 3 本ぶん。自分以外の shard の BEGIN を省いた場合の見積りは、1 シャードあたり接続確立・START TRANSACTION・SAVEPOINT・COMMIT の合計で 0.9〜1.0 ms 前後（各項目の平均の単純な足し算による見積りで、実測の差ではない）。省いた形での応答時間の差は、一時的な変更で測っていない。測るかを決める。
4. **省けるのはクエリが出ない接続の BEGIN のみ（事実）**: その shard にクエリが出る UseCase では、接続確立は BEGIN から最初のクエリへ移るだけで、なくならない。クエリが 1 本も出ない接続は、実 HTTP の 5 API の平均で物理 4 本中 2.92〜3.00 本。
5. **「楽観ロックを基本に」の判断に必要な材料**: (C) のとおり FOR UPDATE は 30 か所で、(ii) 共有データ（Guild・Chat）が 23、(i) 自分の trx は Mailbox の 4 か所（バッチとの競合）。BEGIN の絞り込みと FOR UPDATE の置き換えは別の判断。FOR UPDATE をやめる場合の競合の検知（バージョン列など）は、この文書の範囲外。
6. **未計測の補完**: `Chat/GuildRoom` の窓、自分が shard2 以降のプレイヤーでの実 HTTP、DB が別ホストの環境での BEGIN の内訳。

## 8 再現手順

作業ディレクトリはサーバーのリポジトリ直下。計測用の一時コードは成果物に含めていないため、下記の「一時コード」は自分で書いて、作業後に戻す（`git checkout api/app/Traits/UseCaseTrait.php` と一時ファイルの削除）。

1. 環境を起動する: `make up`（`docker compose ps` で api-php・api-web・db-* が Up）。
2. 一時コードを入れる（コミットしない）:
   - `api/app/Traits/UseCaseTrait.php` の `runTransaction()` で、`beginTransaction()` / `commit()` を呼ぶ前後に `hrtime(true)` を取る。BEGIN の前に `DB::connection($conn)->getRawPdo() instanceof \Closure`（未接続か）を記録し、未接続なら `getPdo()`（接続確立）と `beginTransaction()`（START TRANSACTION / SAVEPOINT）を別々に測る。`$conn->transactionLevel()` も記録する。
   - 窓（BEGIN の直前から COMMIT 完了まで）の `DB::listen` で、`connectionName`・SQL の先頭語（INSERT / UPDATE / DELETE / SELECT。`for update` を含む SELECT は区別）・テーブル名を記録する。COMMIT の呼び出しの中で出た SQL は、窓の本体と分けて記録する（afterCommit の同期ジョブ）。
   - プレイヤーの shard は `ApiSession::resolveConnectionNameForPlayer($id)` で引き直す（`ApiSession` の接続名はインスタンスにキャッシュされ、テストで 1 テスト内に複数プレイヤーを使うと古い値が残るため）。sign_up は `sys_sharding_node_player` への INSERT の `sys_player_id` を使う。
   - 出力は JSON Lines。有効化はファイルの有無で切り替える（環境変数だと FPM に渡りにくいため）。
3. (A) テスト: `docker compose exec -T api-php php artisan config:clear` の後に `docker compose exec -T api-php php artisan test`（`make test-quiet` と同じ）。同じ DB を使うテストは同時に走らせない。
4. (A) 実 HTTP: `python3 .claude/skills/api-latency/scripts/measure.py --scenario .claude/skills/api-latency/scenarios/write.json --count 50 --no-images --output <出力先>`（開発 DB にプレイヤーが 1 人残る）。
5. (B) 単体: api コンテナ内で PHP スクリプトを実行する。流れは次のとおり（30 回＋1 回目除外）。cold は毎回 `DB::purge($name)` で接続を閉じてから、warm は先に `getPdo()` と `select 1` で接続済みにしてから流す。

   ```
   foreach ($list as $name) {            // $list = resolveActiveConnections() と同じ順
       $lazy = $c->getRawPdo() instanceof Closure;
       $t0 = hrtime(true); if ($lazy) $c->getPdo();   // 接続確立
       $t1 = hrtime(true); $c->beginTransaction();    // START TRANSACTION / SAVEPOINT
       $t2 = hrtime(true);
   }
   foreach ($list as $name) { $t = hrtime(true); DB::connection($name)->commit(); /* COMMIT */ }
   ```

   サーバー側の確認は、別の PDO で各 DB に `SHOW GLOBAL STATUS WHERE Variable_name IN ('Connections','Threads_connected')` を前後で取り、増分を見る（確認用の接続が 1 本増える分を引く）。
6. (C): `grep -rn "ForUpdate\|lockForUpdate" api/app packages --include='*.php'`（`packages/*/vendor` とテストを除いて数える）。UseCase との対応は `GuildService`・`ChatService`・Mailbox の UseCase の呼び出しを読む。
7. (D): `grep -rn "hasPlayerData\|findNodeNoHoldingData\|PlayerShardLocatorService" api/app packages --include='*.php'`。
8. 戻す: 一時コードを削除し、`git status` で残るのがこの md だけであることを確かめる。`make check-quiet` と `bash scripts/check-private-info.sh` を通す。
