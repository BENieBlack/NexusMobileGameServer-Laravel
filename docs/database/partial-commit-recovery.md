# 部分 commit の復旧手順

## 目的と範囲

UseCase の書き込みは、BEGIN した接続（`system`・対象プレイヤーの shard・UseCase が宣言した接続）ごとに、`UseCaseTrait` の `runTransaction()` が `foreach` で 1 本ずつ COMMIT する（`api/app/Traits/UseCaseTrait.php`、COMMIT の箇所）。1 本目が確定したあとに 2 本目が失敗すると、片方だけ確定した状態になりうる。

この文書は、その状態になったときの確認と復旧の手順を定める。対象は、**2 本目の失敗で shard 側が確定しなかった場合**。

## 方針（2026-12-20 に人が決定）

- **復旧の対象は shard 側を優先する。** shard の時点復旧は、そのシャードのプレイヤーだけに影響する。
- **`system` は時点復旧しない。** `system` は全プレイヤー共通（ID の採番、フレンド、ギルド、チャット）のため、時点復旧すると関係のない人の操作まで戻る。`system` 側に残った変更は、**行単位の補正**で直す。
- 補正の対象は、`system` に保存されるデータ（ギルド、フレンド、ID の採番など）。

## 前提の事実（確認済み）

| 事実 | 根拠 |
| --- | --- |
| `system` のテーブルには PITR ログが無い | `packages/*/database/migrations/system/` に `log_change_trx`・`log_trx_change` は無い |
| PITR ログ（`log_change_trx`）は、対象 shard の業務データと同じ DB の同じ transaction に入る | `packages/nexus-core/database/migrations/shard/` の PITR のテーブル、`docs/design/write-transaction-shard-narrowing.md` の 5 節 |
| そのため shard の COMMIT が失敗すると、PITR ログも一緒に確定しない | 同上 |
| 失敗時のログ（`Transaction failed in UseCase`）は、エラーメッセージ・ファイル・行・トレースだけを出す | `UseCaseTrait` の catch 節 |

**含意**: 2 本目（shard）が失敗したとき、`system` 側の変更を示す記録は DB に残らない。`system` 側の補正は、DB のログからは再現できない。手がかりは、失敗したリクエストの情報（対象プレイヤー、リクエスト ID、API の種類）に限られる。

## 手順

### 1. 検知と特定

1. 次のいずれかで失敗を見つける: `Transaction failed in UseCase` のログ、API の 500、Slack のエラー通知。
2. 失敗したリクエストを特定する: 対象の `sys_player_id`、API（UseCase の名前）、発生時刻、リクエスト ID。
   - **現状の不足**: 失敗ログに、リクエスト ID・`sys_player_id`・UseCase の名前が含まれない。特定には、リクエストの時刻とアクセスログの突き合わせが要る。これは改善項目（後述）。

### 2. shard 側の確認

1. 対象 shard で、失敗したリクエストの業務データが確定していないことを確かめる（業務テーブルと `log_change_trx` の両方に、そのリクエストの行が無いこと）。
2. 確定していなければ、`system` 側だけが残っている。

### 3. `system` 側の補正

1. 失敗したリクエストが `system` に残した変更を、API の仕様から列挙する。対象は次のテーブル（ID の採番、フレンド、ギルド、チャット、認証など）。
   - フレンド: `packages/nexus-friend/database/migrations/system/`
   - ギルド: `packages/nexus-guild/database/migrations/system/`
   - チャット: `packages/nexus-chat/database/migrations/system/`
   - 認証・プレイヤー: `packages/nexus-core-auth/database/migrations/system/`、`packages/nexus-core/database/migrations/system/`
2. 残った変更が、他の人の後続の操作に依存していないかを確かめる。
   - 依存していなければ、その行を失敗前の状態に戻す（または、shard 側と揃える）。
   - 依存していれば、補正の方法を決めるまで作業を止め、人に相談する。
3. 補正は SQL を書いて、人の承認を得てから実行する。補正の SQL は、この文書の手順に沿って、本番で実行する前に開発環境で確かめる。

### 4. shard の時点復旧（補正で直せない場合のみ）

1. 対象 shard の時点復旧が必要になった場合だけ行う。影響は、**その shard の全プレイヤー**に及ぶ。
2. 戻す時点、復旧の操作、確認の方法は、**未決**（後述）。決まるまでは実行しない。

### 5. 確認

1. 対象プレイヤーのデータを確かめる: `system` 側の行（ギルド、フレンド、ID）と、shard 側の業務テーブルが、互いに矛盾しないこと。
2. 失敗したリクエストを、同じ内容で再実行したときに、二重に反映されないこと（冪等性の確認）。

## 未決事項（人が決める）

1. shard の時点復旧の操作（バックアップの方式、保持期間、戻せる単位）。
2. 補正 SQL の作成と承認の流れ（誰が作り、誰が承認するか）。
3. 手順の練習をどの環境で行うか（開発環境、または本番相当の環境）。
4. 失敗の検知の方法（Slack 通知の対象、アラートの閾値）。

## 改善項目（前提を強くするための別 PR 候補）

1. 失敗ログに、`unique_request_id`・`sys_player_id`・UseCase の名前を入れる（特定を速くする）。
2. `UseCaseTrait` の COMMIT の箇所のコメント「完全な整合性保証」は、2 本の DB をまたぐ原子性までは保証しないため、表現を直す。
3. `system` 側の変更を、補正のために記録する方法を決める（現状は記録が無い）。
