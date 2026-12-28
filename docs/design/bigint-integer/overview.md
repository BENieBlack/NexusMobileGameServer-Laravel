# 整数列の BigInt 移行（設計）

規約: `.claude/database.md` の「整数列は `boolean` 以外 BigInt」（[ADR 0006](../../../../Nexus/docs/adr/0006-integer-columns-are-bigint.md)。ADR は Nexus にある）。この文書は、規約の「既存列の移行は別作業」を進めるための設計。対象の決定は、人が次のとおり行った。

- 対象: `boolean` 以外の整数列。`deploy_key` は対象外（既に BIGINT の規約どおり）。`is_` で始まる整数列は無い（確認済み）。
- Laravel の標準テーブル（`jobs`・`cache` 系）を含める（人の決定。226 列のまま進める）。

## 対象（2026-12-28 時点、main で数えた値）

| 項目 | 数 |
| --- | --- |
| マイグレーションのファイル | 58（`packages/*/database/`・`api/database/`・`tool/database/`） |
| 整数型の列の定義 | 226 |
| 内訳 | `unsignedInteger` 159・`integer` 49・`unsignedTinyInteger` 13・`unsignedSmallInteger` 3・`smallInteger` 2 |
| 除外 | `boolean` 75 列（規約どおり TinyInt のまま）・`deploy_key`（対象外） |

`unsignedTinyInteger` の 13 列（`rarity`・`bonus_rarity`・`vip_level`・`before_vip_level`・`after_vip_level`・`node_no`・`attempts`）は、`boolean` ではないので BigInt にする（規約の線引き。ENUM は対象外）。

場所ごとの件数（上位）: `packages/nexus-core/database` 31・`tool/database` 31・`api/database` 27（うち Laravel 標準の 24 定義が `master/`・`system/` に重複して入る）・`nexus-gacha` 25・`nexus-vip` 25・`nexus-core-billing` 21。

## 方針

1. **既存のマイグレーションは書き換えない。** デプロイ済みの migration を編集すると、既存の環境と食い違う。変更は、列ごとに新しい migration（`change()` で `->change()` を使う ALTER）を足す。
2. **場所ごとに PR を分ける。** 1 PR は 1 つのパッケージ（または `api/` の 1 グループ）。各 PR は、その場所の列だけを変える。
3. **trx・log（シャード）は最後。** シャードごとに DB が分かれ、`id` の UUID 変換（`UuidPrimaryKey`）との関係がある。TiDB モードの扱いは、実装前に確かめる（下の「未確認」）。
4. **Model・テスト・API の型を同じ PR で揃える。** 列の型が変わると、Model の cast・テストのフィクスチャ・API の JSON の型が変わる。
5. **検査を入れる。** 規約の Architecture テストに、新しいマイグレーションで整数列を INT 系で定義していないことを検査する項目を足す（既存の違反は許可リストに積み、移行の PR で 1 行ずつ消す）。

## 影響（確認すること）

- **ALTER のロック・時間**: 大きいテーブル（log・trx）の ALTER は、ダウンタイムの見積もりが要る。本番の行数を見積もってから、順番と実行時間を決める。
- **クライアントの JSON**: API が返す整数は、BigInt になっても JSON の数値のまま。GDScript の `float` 経由では 2^53 を超える値が丸められる。値の範囲（実際に 2^31 を超える値があるか）を、列ごとに確かめる。
- **配信の SQLite**: 整数系は INTEGER に写るため、型の変更は不要の見込み（確認する）。
- **インデックス・ストレージ**: 列が 8 バイトになり、インデックスも大きくなる。

## 未確認（実装の前に決める）

- TiDB モードの trx・log で、整数列の BigInt 化が `UuidPrimaryKey` や参照列（`{trxテーブル名}_id`）に影響するか。
- Laravel 標準テーブル（`jobs`・`cache`）の ALTER が、Laravel の本体のマイグレーションと衝突しないか。
- 本番の行数（テーブルごと）。ALTER の見積もりに必要。

## 作業の順（案）

1. 規約の追記（済み）と、この設計の承認。
2. Architecture テストの追加（既存の違反を許可リストに積む）。
3. パッケージごとの移行 PR（小さいものから）。
4. trx・log（シャード）の移行 PR（TiDB の確認の後）。
5. クライアントの確認（JSON の数値の範囲）。

## 完了の条件

- 対象の 226 列が、すべて BigInt になっている（`boolean`・`deploy_key` を除く）。
- Architecture テストが、INT 系の整数列の新規定義を検出する。
- 既存のテスト（PHPUnit）と、配信・API の確認が通る。
