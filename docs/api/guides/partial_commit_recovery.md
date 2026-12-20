# 部分コミット時の整合確認と復旧の運用手順

`executeWithTransaction()` は複数の DB 接続を 1 本ずつ commit する。途中の commit だけが失敗すると、接続によって「確定した」「戻った」が分かれる（部分コミット）。この文書は、運用者（当番）が障害の通知を受けてから、何を見て、どう判断し、どう直すかを上から辿るための手順書。

- 凡例: 「確認」= コードを読んで確かめた。「推定」= 読んでも確かめていない見立て。「未確認」= 調べていない。
- パスは `パス:行`（リポジトリ直下からの相対）。SQL の `<...>` は、状況に合わせて置き換える。
- **現状、部分コミットを検知・修復する専用のコマンドは無い**（4・5 節）。手で SQL を書くので、書き込み系は必ずレビューを受ける。
- 表名の注意: PITR の変更ログの表は **`log_change_trx`**（`packages/nexus-core/database/migrations/shard/2026_01_01_000001_create_pitr_tables.php`）。`packages/nexus-core/src/Pitr/README.md` にあった `log_trx_change` は誤記で、同じ PR で直した。

## 0. 復旧の方針（2026-12-20 に人が決定）

- **復旧は shard 側を優先する。** 2 本目（自分の shard）の commit が失敗した場合、shard は戻っているので、shard の時点復旧は不要。
- **`system` は時点復旧しない。** `system` は全プレイヤー共通（ID の採番、フレンド、ギルド、チャット）のため、時点復旧すると関係のない人の操作まで戻る。`system` 側に残った変更は、**行単位の補正**で直す。
- 補正の対象は、`system` に保存されるデータ（ギルド、フレンド、プレイヤー ID など）。
- **ID の採番（AUTO_INCREMENT）は戻さない。** 採番はテーブル単位の状態で、失敗した commit の中で採った ID は、行を消しても戻らないのが通常。採番を巻き戻すと、他の取引と ID が衝突する。失敗で挿入した行を削除したあとは、**採番のギャップ（欠番）として残す**。「行を補正する」は、行の値を揃えることか、行を消すことに限り、採番値は触らない。
- shard の時点復旧は、補正で直せない場合だけ。影響はその shard の**全プレイヤー**に及ぶ。操作・戻す時点の決め方は未決（人が決める。7 節）。

## 1. 何が起きうるか

`api/app/Traits/UseCaseTrait.php` の `runTransaction()` の流れ（確認）。

1. BEGIN（`:155-165`）: system → 自分の shard → `#[TransactionConnections]` で宣言した接続、の順（`resolveNarrowedConnections()`、`:398`）。途中の BEGIN が失敗したら、BEGIN 済みを ROLLBACK して再送出する。何も確定しない。
2. callback → `flush()`（trx の書き込みと `log_change_trx`）→ `execAllLogs()`（`log_*`）。ここまでの失敗は、全接続を ROLLBACK して終わる。何も確定しない。
3. COMMIT（`:198-202`）: BEGIN した順に `foreach` で 1 本ずつ commit する。**ここだけが部分コミットになりうる。**
4. COMMIT で例外が出ると、catch（`:204-`）が `rollBackConnections()`（`:375`）で全接続に ROLLBACK を試す。ROLLBACK 自体が失敗したら `Log::emergency('Rollback failed', ...)` を出し、次の接続へ進む（1 本の失敗で他を止めない）。捕捉するのは `Exception` だけ（`:380`）。`Error` は捕まえないので、その接続より後ろの ROLLBACK が行われず、その `Error` が元の例外を差し替える（確認）。

`narrow` と `all` の違い（`docs/design/write-transaction-shard-narrowing.md`）。2026-12-13 の改定でフラグ切り替えは廃止され、**TiDB 以外は常に system ＋自分の shard（＋宣言）に絞る**（旧 `all` は system ＋全 shard）。TiDB だけは system ＋全 shard で、shardN は同名で 2 回 BEGIN・commit される（`api/tests/Feature/Persistence/WriteTransactionScopeNarrowTest.php:189`）。`api/config/sharding.php` にモードの設定は無い。

| 失敗した commit | 残るもの | 判定 |
| --- | --- | --- |
| 1 本目（system） | 全接続が戻る。何も残らない | 通常のエラーと同じ |
| 2 本目（自分の shard） | **system だけ確定**。shard（`trx_*`・`log_*`・`log_change_trx`）は戻る | 部分コミット。主な想定 |
| 3 本目（宣言した別 shard） | system と自分の shard が確定、宣言した shard は戻る | 部分コミット（宣言のある UseCase のみ） |
| COMMIT 後の処理の例外 | **全接続が確定済み**。catch は COMMIT 完了後（`pullUpdatedResources()` 以降。`:234` 付近）を囲わない。UseCase が `executeWithTransaction()` の後に投げた例外（Controller・Response の組み立てなど）も同じ | HTTP 500 だが何も戻らない（5 節パターン D） |
| `afterCommit` の同期ジョブの例外 | コールバックは最後に BEGIN した接続の commit の中で発火する（設計 4.5 節）。例外はその commit 中に出るので、**system と他の接続は確定済み**。最後の接続の確定は、例外の伝わり方次第（未確認） | 部分コミットの 1 経路。通知ジョブなど |
| ROLLBACK の失敗 | その接続が未 ROLLBACK のまま残りうる。DB 側は切断・タイムアウトで戻す（推定） | `emergency` ログで検知 |

- 「shard だけ確定、system は戻る」は、順序上は起きない。ただし commit の応答が返らない（ネットワーク断など）のに DB 側は確定済み、という場合、エラーなのに確定している（推定）。エラー応答でも**確定済みの可能性**を常に疑う。
- 確定済みの接続へ catch が ROLLBACK しても何も起きない（推定。Laravel の `rollBack()` の挙動で、`vendor/` は読んでいないので未確認）。

## 2. 検知

| 何が出るか | どこに出るか | 見方 |
| --- | --- | --- |
| `Transaction failed in UseCase`（`error`・`file`・`line`・`trace`） | アプリのログ（`Log::error`） | commit 失敗か callback の失敗かは `file`・`line` で見分ける（commit なら `UseCaseTrait.php` の `:200` 付近） |
| `Rollback failed`（`connection`・`error`） | アプリのログの `emergency` レベル（既定チャンネル。`api/config/logging.php`）。**既定の設定では Slack に出ない**（`stack` は `LOG_STACK` で決まり、既定は `single`。`slack` チャンネルも定義されている。`api/config/logging.php:55-58`）。本番の `LOG_STACK` を確認する | この文字列を必ず検索する。出ていたら 5 節のパターン C |
| `Exception in API request`、Slack の `[APIエラー] <URL> - <errorCode>: <message>` | `api/app/Exceptions/ApiExceptionRenderer.php`、`packages/nexus-core-security/src/Services/SlackErrorNotifier.php`。`SLACK_ERROR_POST_CHANNEL` と `SLACK_BOT_TOKEN` が未設定なら Slack には出ない | Slack には URL・ErrorCode・Exception・Message・スタックトレース上位 10 行・POST ヘッダ・ボディが載る（機密はマスク） |

- 部分コミットは GameException ではなく DB の例外（`PDOException` など）として来る（推定）。HTTP ステータスは `getCode()` が 100〜599 の整数ならそれ、それ以外は **500**。`error_code` は `(int) ($e->getCode() ?: 999)`（`ApiExceptionRenderer.php:76-77`、`:92-101`）。DB 例外の `getCode()` は SQLSTATE の文字列のことが多く、その場合 `error_code` は数字への変換値（`0` になりうる）。**error_code では commit 失敗と断定できない**（推定）。`security.slack_ignore_error_codes`（`packages/nexus-core-security/src/Config/security.php:81`。既定は空）に該当するコードは Slack に通知されない。
- 本番ではレスポンスの `message` が固定文言 `An error occurred. Please contact support.` に置き換わる（`packages/nexus-core/src/ValueObjects/ErrorResponse.php`）。詳細はログと Slack にだけある。
- 検知の穴: `Transaction failed in UseCase` は commit 失敗と、callback の失敗（ROLLBACK で正常に戻る）の両方で出る。**commit での失敗を区別する専用のログ・メトリクスは無い**（確認）。

## 3. 影響範囲の特定

最初に、Slack またはログから **発生時刻・URL（API のパス）・プレイヤー**を控える（プレイヤーは POST ボディや認証から特定）。

| 手がかり | 内容 | 注意 |
| --- | --- | --- |
| `log_change_trx` の `sys_player_id`・`api_endpoint`・`system_at`・`shard_connection` | shard の trx の変更（`before_data`・`after_data`）。`api_endpoint` は `request()->path()`（`packages/nexus-core/src/Pitr/Traits/LogsChanges.php`） | **部分コミットでは shard 側が戻るので、失敗した要求の行は残らない**。ログから失敗要求を探すのではなく、「system だけ変わって shard が変わっていない」を探す（4 節） |
| `log_change_trx.unique_request_id` | `X-Request-ID`、無ければ `X-Amzn-Trace-Id`、無ければ**ランダムな UUID**（同ファイルの `resolveRequestId()`） | 冪等キー `X-Unique-Request-Identifier` とは**別物**。クライアントの冪等キーとは突き合わせられない（確認） |
| ガチャ・交換などの `log_*` の `unique_request_id` | 冪等キーが入る（Draw は `api/app/Domain/Gacha/UseCases/DrawUseCase.php:52`・`:66`・`:101`、Exchange は `api/app/Domain/Trade/UseCases/ExchangeUseCase.php:32-33` の `setUniqueRequestId`。ヘッダーの取得は `api/app/Http/Requests/_BaseRequest.php:65`）。**冪等キーが無いと Draw はランダムな UUID** になる。Controller から UseCase へ渡す経路は未確認 | shard の `log_*` も戻るので、部分コミットの要求の行は残らない |
| system 側の更新 | 各表の `updated_at` など | **system の変更は PITR のログに入らない**（`LogsChanges` を使うのは `_BaseTrxRepository` だけ。確認） |

冪等キーの扱い（`packages/nexus-core-security/src/Middleware/IdempotencyMiddleware.php`。確認）。

- 処理の前に `Cache::add` でキーを予約する（`__PROCESSING__`、300 秒）。応答が 2xx ならキャッシュ（既定 24 時間）、2xx 以外は `Cache::forget`、例外でも `Cache::forget`。
- したがって **部分コミットの失敗（HTTP 500）ではキーは残らず、クライアントが同じキーで再送すると、もう一度処理される**。system が確定済みなら、system の変更が**二重に当たる**おそれがある。
- GameException は HTTP 299 で返り、2xx として**キャッシュされる**。部分コミットは GameException ではないので当たらない（推定）。
- 冪等キーが無いリクエスト・認証前のエンドポイント（sign_up・sign_in）は、そもそも冪等性の保護が無い。

## 4. 整合の確認

### 使える既存の仕組み（確認済み）

| 仕組み | 使えるか |
| --- | --- |
| `pitr:backfill-log-shard-connection`（`api/app/Console/Commands/Pitr/BackfillLogShardConnectionCommand.php`） | 過去データの `shard_connection` の補正用。**整合確認・復旧には使わない** |
| `log_change_trx_*`（テーブル別。`_wallet`・`_mailbox`・`_stamina`・`_gacha`・`_player`・`_diamond`・`_in_app_purchase` など。各パッケージの `database/migrations/shard/`。例: `packages/nexus-wallet/database/migrations/shard/2026_01_01_000001_create_wallet_log_tables.php:20`） | 表はあるが、書き込むコードが `api/app`・`packages/*/src` に見当たらない（grep。書き込みは `TrxChangeLogger.php:103` の `log_change_trx` 1 本だけ）。空のはずなので、**整合確認には使わない**。実 DB では未確認。読むのは運営ツールの履歴画面（`tool/app/Http/Controllers/PlayerHistoryController.php:19-28`）だけ。`log_action_api_access` と同じ扱い（7 節） |
| `log_pitr_verification`・`log_pitr_recovery` | 表はあるが、**書き込むコードが無い**（作成するマイグレーションだけ）。空のはず |
| `pitr:verify`・`pitr:recover` | **実在しない**（`packages/nexus-core/src/Pitr/README.md` の「将来実装予定」）。`packages/nexus-core/src/Pitr/Commands/` にあるのは `ShardMigrateCommand`・`ShardRollbackCommand`（マイグレーション用）だけ |

**現状、整合を突き合わせる専用のコマンドは無い。手で SQL を書く。** 以下は読み取り専用の例。プレイヤーの shard へ、読み取り専用の権限で流す（shard は system の `sys_sharding_node_player` → `sys_sharding_node` で引く。#132 より前の行は別 shard に入っていることがある。`BackfillLogShardConnectionCommand` の冒頭）。

```sql
-- (a) 対象プレイヤーの、障害の前後の PITR ログ
SELECT id, unique_request_id, operation, table_name, primary_key, system_at, api_endpoint
FROM log_change_trx
WHERE sys_player_id = <sys_player_id>
  AND system_at BETWEEN '<障害の少し前>' AND '<障害の少し後>'
ORDER BY system_at;

-- (b) 障害の時刻に、そのエンドポイントの変更が shard に残っているか
SELECT COUNT(*) FROM log_change_trx
WHERE sys_player_id = <sys_player_id> AND api_endpoint = '<パス>'  -- 先頭の / は付けない（request()->path()。コンソール由来は 'console'）
  AND system_at BETWEEN '<障害の少し前>' AND '<障害の少し後>';
```

system 側は、その API の UseCase が更新する表（UseCase を読んで特定する）を、`updated_at` のある表について時刻で絞って SELECT する。`updated_at` は DB の時刻、`log_change_trx.system_at` はアプリの時刻（`.claude/database.md` 8 章。デバッグで時刻をずらすと連動する）なので、ずれがありうる。**幅を広めに取る**。

```sql
SELECT * FROM <system の表> WHERE <プレイヤーの列> = <sys_player_id>
  AND updated_at BETWEEN '<障害の少し前>' AND '<障害の少し後>';
```

判定: **system に障害時刻の更新があり、同じ時刻・エンドポイントの shard の `log_change_trx` が無い**（かつ trx の変更も無い）→ 2 本目の失敗による「system だけ確定」の疑い。ただし**先に、同じエンドポイントが障害の前後に正常終了したとき shard の `log_change_trx` を残しているか**を (a)(b) で確かめる。system だけを更新する API や、`recordPitrLog` で差分が空の UPDATE は `log_change_trx` を残さない（`packages/nexus-core/src/Repositories/Shard/_BaseTrxRepository.php:338` の `! empty($diff)`）ので、そのエンドポイントでは「無い」が正常で、**誤検知（正常を部分コミットと見る）になる**。この判定は、UseCase が shard の trx を必ず変更する API でだけ使う。逆に shard の変更が残っているのに system が無い場合は、エラー応答でも commit が確定していた（1 節の推定）か、別の要因を疑う。**更新対象は UseCase ごとに違うので、機械的には突き合わせられない。**

## 5. 復旧

**書き込み系の SQL（UPDATE・DELETE）は、必ず本番で実行する前にレビューを受ける。** 実行前に、同じ `WHERE` の `SELECT COUNT(*)` で対象行数が想定どおりか確かめ、対象行の SELECT 結果を退避する。この文書の SQL は考え方の例で、そのまま流さない。

| パターン | 状態 | 対応 |
| --- | --- | --- |
| A. system だけ確定、shard は戻る | 例: system の更新だけ入り、trx の結果が無い | **0 節の方針: shard の時点復旧は不要。system は時点復旧せず、下の行単位の補正で直す。** 1) UseCase から、system と shard に書くはずだった変更を特定する。挿入された行は削除してよいが、AUTO_INCREMENT の値は戻さず、欠番として残す。2) 影響が小さければ、プレイヤーの再操作で揃える（運営ツールに補填の機能は見当たらない。`tool/` を grep。画面は履歴・プレイヤー参照・マスター取り込み・管理者管理など）。再操作は、system の二重適用の有無を確かめてから案内する。3) 手で戻す場合、system は PITR のログが無いので、更新前の値は DB のバックアップ・他のログから決める（推定で書き換えない）。4) 戻す SQL はレビューと行数確認の後に流す |
| B. 宣言した別 shard の commit 失敗 | 自分の shard は確定、宣言した shard は戻る | 宣言した shard の `log_change_trx` に行が無いことを確認し、書くはずだった行を UseCase から特定して揃える |
| C. ROLLBACK 失敗（`Rollback failed`） | その接続の BEGIN 後の変更が、未 ROLLBACK のまま残りうる | まず該当 DB 側の実行中のトランザクションを確認する（確認の方法は未確認）。通常の PHP-FPM はリクエストの終了で接続が閉じ、DB 側が戻す（推定）。再起動が要るのは、接続を持ち続ける実行形態（キューの worker など）に限られる可能性があるので、そのプロセスが該当するか先に確かめる。残るなら、影響範囲を確認し、レビューを受けてから、そのプロセスを再起動して接続を切り、DB に戻させる（推定）。そのあと 4 節で、確定した行が無いか確かめる |
| D. 全接続が確定済みでエラー応答 | COMMIT 後の処理の例外（1 節）。shard の `log_change_trx` と system の**両方に変更が残っている**。commit 応答が返らない場合（推定）も同じ見え方 | 変更は確定済みなので戻さない。`IdempotencyMiddleware` は 2xx 以外でキーを `forget` するため、**同じ冪等キーの再送は確定済みの処理をもう一度行う**（二重付与など）。当番はプレイヤーへの再操作の案内を止め、確定済みの内容をレビュー者と確認する。確定済みでよいか UseCase を読んで判断する |

`log_change_trx` の `before_data`・`after_data` による手での戻し方の考え方。**対象は shard の trx だけ**。

- 確定してしまった trx を戻すときは、対象行の `log_change_trx` を `system_at` の新しい方から逆順に読み、`UPDATE` は `before_data`（変更前の行全体）で書き戻し、`INSERT` は行を削除し、`DELETE` は `before_data` から行を再 INSERT する。`UPDATE` の `after_data` は**差分だけ**（`packages/nexus-core/src/Repositories/Shard/_BaseTrxRepository.php` の `recordPitrLog`）。
- 復旧用のコマンドは無い（`log_pitr_recovery` の書き手も無い）。この戻しは**手作業で、動かした実績が無い**。

**やってはいけないこと**（根拠は 1・3 節）。

- 同じ冪等キーでの再実行を前提にしない。失敗ではキーが残らず、再送はそのまま再実行される。system が確定済みなら二重に当たる。復旧が済む前にプレイヤーへ再操作を案内しない。
- system の変更を `log_change_trx` で戻そうとしない。**system の変更は PITR のログに無い**。
- `log_change_trx`・`log_pitr_*` を直さない（追記専用。`.claude/database.md` の 8 章。例外は `BackfillLogShardConnectionCommand`）。
- エラー応答だけで「何も変わっていない」と決めない（1 節）。

## 6. 訓練

既存のテストに「2 本目の commit だけを失敗させる」ものは**無い**。commit の順序と ROLLBACK の本数を見る `api/tests/Feature/Persistence/WriteTransactionScopeNarrowTest.php` が、`TransactionBeginning`・`TransactionCommitted`・`TransactionRolledBack` を記録している（実装の手本になる）。

| 方法 | 内容 |
| --- | --- |
| テストを足す（推奨） | 上のテストと同じ形で、commit 直前のイベント（Laravel の `TransactionCommitting`。推定）の listener で、自分の shard の接続のときだけ例外を投げる。system が確定し shard が戻ることを assert する。実行は `make test`（Docker 上。CLAUDE.md） |
| 開発環境で手で | shard の DB コンテナを、commit の直前だけ止める必要があり、タイミングの再現が難しい。テストの方が確実 |
| 手順の通し訓練 | 上で作った「system だけ変更」の状態を使い、2〜5 節を辿る。書き込み系の SQL は開発 DB だけで流し、レビューの手順も通す |

頻度の目安（**仮置き**）: 当番の初回と、UseCase の宣言（`#[TransactionConnections]`）や commit の仕組みを変えたとき。定期は四半期に 1 回。

## 7. 既知の限界

- 専用の検知・整合確認・復旧のコマンドは無い。手順は手作業の SQL に頼る（4・5 節）。
- 未決（人が決める）: shard の時点復旧の操作（バックアップの方式・保持期間・戻せる単位）、補正 SQL の承認の流れ、練習の環境。
- 失敗した要求を冪等キーから特定できない（PITR の `unique_request_id` は冪等キーと別の値。3 節）。
- system の変更は PITR のログに入らない。system だけ確定した場合の「変更前」は残らない。
- commit での失敗を、他の失敗と区別して数える仕組みが無い（2 節）。
- 未確認: TiDB モードでの commit の途中失敗、Laravel の `commit()`・`rollBack()` の細かい挙動（`vendor/`）、`afterCommit` の同期ジョブの例外が呼び出し元へどう伝わるか、本番での実測。
- `log_action_api_access` の書き手は `api/app` と `packages/*/src` に見当たらない（grep。migration と seeder だけ）。
- `all`（旧モード）は 2026-12-13 に廃止済みなので、TiDB 以外での `all` の挙動は扱わない。

## 関連文書

- `.claude/architecture.md` の「7. UnitOfWork とトランザクション」
- `docs/design/write-transaction-shard-narrowing.md`（接続の絞り込み、BEGIN・COMMIT の順序。4.5 節）
- `packages/nexus-core/src/Pitr/README.md`（PITR の概要。表名は `log_change_trx` が正。同じ PR で `log_trx_change` を直した）
- `docs/api/guides/idempotency.md`（冪等キーの仕様）、`docs/api/guides/player_request_lock.md`（同じプレイヤーの同時リクエスト）
- `docs/archive/`（過去の PITR 設計資料。現在のコードと食い違うので、**現行の根拠にしない**）
