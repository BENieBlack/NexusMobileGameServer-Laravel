# docs の索引

サーバーの文書の置き場と一覧。新しい文書は、下の「置き場」の表に従って置く。

## 置き場

| ディレクトリ | 置くもの |
| --- | --- |
| [design/](design/) | 機能ごとのサーバー設計（`<機能>/db.md`・`api.md`・`sequence.md`）。Nexus の進め方の S2 で決まった置き場で、API と運営ツールにまたがる。1 本の判断文書・開発ツールの設計は `design/` 直下か `<名前>/design.md` |
| [measurements/](measurements/) | 設計の根拠にした計測の記録 |
| [api/guides/](api/guides/) | ゲーム API の、現行の仕様・規約・運用手順 |
| [api/features/](api/features/) | ゲーム API の、機能ごとの解説（Nexus の進め方より前に書かれたもの） |
| [tool/](tool/) | 運営ツールの文書 |
| [database/](database/) | API と運営ツールが共通で使う DB（シャーディングなど） |
| [evaluations/](evaluations/) | プロジェクトの評価レポート |
| [proposals/](proposals/) | まだ採否の決まっていない提案 |
| [archive/](archive/) | 過去の設計資料。現在のコードと食い違う。冒頭の注記を読み、現行の仕組みの根拠にしない |

ファイル名は英小文字のスネークケース（`design/` の機能名と `measurements/` はケバブケース）。

## 機能の設計（design/）

| 機能 | 文書 |
| --- | --- |
| title-to-home（タイトルからホームまで） | [db](design/title-to-home/db.md)・[api](design/title-to-home/api.md)・[sequence](design/title-to-home/sequence.md) |
| home-player-info（ホームのプレイヤー情報） | [db](design/home-player-info/db.md)・[api](design/home-player-info/api.md)・[sequence](design/home-player-info/sequence.md) |
| login-bonus-calendar（ログインボーナスのカレンダー） | [db](design/login-bonus-calendar/db.md)・[api](design/login-bonus-calendar/api.md)・[sequence](design/login-bonus-calendar/sequence.md) |
| free-diamond-item（無償ダイヤのアイテム化） | [db](design/free-diamond-item/db.md)・[api](design/free-diamond-item/api.md)・[sequence](design/free-diamond-item/sequence.md) |
| mailbox（メールボックス） | [db](design/mailbox/db.md)・[api](design/mailbox/api.md)・[sequence](design/mailbox/sequence.md) |
| information（お知らせ） | [db](design/information/db.md)・[api](design/information/api.md)・[sequence](design/information/sequence.md) |
| notification（通知） | [db](design/notification/db.md)・[api](design/notification/api.md)・[sequence](design/notification/sequence.md) |
| master-distribution（マスターデータの配信） | [db](design/master-distribution/db.md)・[api](design/master-distribution/api.md)・[sequence](design/master-distribution/sequence.md) |
| mst-id-introduction（マスターの ID の導入） | [db](design/mst-id-introduction/db.md)・[api](design/mst-id-introduction/api.md)・[sequence](design/mst-id-introduction/sequence.md) |
| api-trace（1 リクエストの処理の流れを画像にするスキル） | [design](design/api-trace/design.md) |
| tool-role-permission（運営ツールの認可の第 2 段。担当者のロールでページ単位に許可する） | [design](design/tool-role-permission/design.md) |
| 書き込みトランザクションの接続の絞り込み | [write-transaction-shard-narrowing](design/write-transaction-shard-narrowing.md)（計測: [measurements/write-transaction-connections](measurements/write-transaction-connections.md)） |

## ゲーム API

### 仕様・規約・運用（api/guides/）

| 文書 | 内容 |
| --- | --- |
| [api_resources](api/guides/api_resources.md) | API ごとの、プレイヤーの状態（`updated_resources`）の返し方 |
| [api_flow](api/guides/api_flow.md) | API の推奨の呼び出し順 |
| [client_authentication](api/guides/client_authentication.md) | sign_up の署名検証・デバイス認証 |
| [player_request_lock](api/guides/player_request_lock.md) | 同じプレイヤーの同時リクエスト（409 / 503）と再試行 |
| [partial_commit_recovery](api/guides/partial_commit_recovery.md) | 複数接続の commit が途中で失敗したとき（部分コミット）の、検知・整合確認・復旧の運用手順 |
| [idempotency](api/guides/idempotency.md) | 冪等性（`X-Unique-Request-Identifier`）の実装ガイド |
| [idempotency_implementation_summary](api/guides/idempotency_implementation_summary.md) | 冪等性の実装の完了報告（2026-03） |
| [terms_html](api/guides/terms_html.md) | 規約の HTML の置き場・使えるタグ・改版の手順 |
| [wallet_managed_item_migration](api/guides/wallet_managed_item_migration.md) | アイテムを Wallet 管理に切り替える手順 |
| [coding_conventions](api/guides/coding_conventions.md) | コーディング規約（Request / Response / Data の命名とディレクトリ） |
| [naming_conventions](api/guides/naming_conventions.md) | Repository / Model / DTO / Controller / Service / UseCase の命名 |
| [repository_pattern](api/guides/repository_pattern.md) | Repository パターンとキャッシュ |
| [static_analysis](api/guides/static_analysis.md) | 静的解析とアーキテクチャテスト |

### 機能の解説（api/features/）

| 文書 | 内容 |
| --- | --- |
| [gacha_system_design](api/features/gacha_system_design.md) | ガチャの設計 |
| [gacha_implementation](api/features/gacha_implementation.md) | ガチャの実装ガイド（英語） |
| [guild_implementation](api/features/guild_implementation.md) | ギルドの実装ガイド（英語） |
| [mailbox_design](api/features/mailbox_design.md) | メールボックスの設計（現行の設計は [design/mailbox/](design/mailbox/)） |
| [event_platform_design](api/features/event_platform_design.md) | イベント基盤の設計（設計中） |

## 運営ツール（tool/）

[tool/README.md](tool/README.md)。ツールだけの文書はまだ無い。ツールに関わる設計は、機能ごとに `design/` にある（例: マスターデータの配信は [design/master-distribution/](design/master-distribution/)）。

## API と運営ツール共通の DB（database/）

| 文書 | 内容 |
| --- | --- |
| [sharding_migration_system](database/sharding_migration_system.md) | シャーディング対応のマイグレーション |

## 評価・提案

| 文書 | 内容 |
| --- | --- |
| [evaluations/project_evaluation_2026-11-03](evaluations/project_evaluation_2026-11-03.md) | プロジェクト評価（最新） |
| [evaluations/project_evaluation_2026-09-01](evaluations/project_evaluation_2026-09-01.md) | プロジェクト評価（品質ゲート整備後） |
| [evaluations/project_evaluation_2026-08-12](evaluations/project_evaluation_2026-08-12.md) | プロジェクト評価（初回） |
| [proposals/service_migration_proposal](proposals/service_migration_proposal.md) | Service を Domain 層からパッケージ層へ移す提案 |

## 過去の設計資料（archive/）

現在のコードと食い違う（ログ専用 DB の廃止、接続名を受け渡す API の廃止など）。各文書の冒頭の注記を読む。

| 文書 | 内容 |
| --- | --- |
| [comeback_login_bonus_design](archive/comeback_login_bonus_design.md) | カムバックログインボーナスの設計 |
| [comeback_login_bonus_extension](archive/comeback_login_bonus_extension.md) | カムバックログインボーナスの拡張ガイド |
| [comeback_login_bonus_usage](archive/comeback_login_bonus_usage.md) | カムバックログインボーナスの使用ガイド |
| [vip_login_bonus_design](archive/vip_login_bonus_design.md) | VIP ログインボーナスの設計 |
| [vip_system_design](archive/vip_system_design.md) | VIP ポイント管理の設計 |
| [trx_point_in_time_recovery](archive/trx_point_in_time_recovery.md) | TrxDB の PITR（基本設計） |
| [trx_pitr_synchronized_transaction](archive/trx_pitr_synchronized_transaction.md) | TrxDB の PITR（同時トランザクション方式） |
| [pitr_implementation_summary](archive/pitr_implementation_summary.md) | PITR の実装の完了報告 |
| [log_db_sharding_design](archive/log_db_sharding_design.md) | ログ DB のシャーディング設計 |
| [sharding_expansion_guide](archive/sharding_expansion_guide.md) | シャード増設の手順 |
| [library_progress](archive/library_progress.md) | ライブラリ化の進捗レポート |
