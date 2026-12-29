# 整数列の BigInt 移行（設計）

規約: `.claude/database.md` の「整数列は `boolean` 以外 BigInt」（Nexus の ADR 0006 `0006-integer-columns-are-bigint.md`）。この文書は、規約の「既存列の移行は別作業」を進めるための設計。

## 決定（人が行った）

- **対象**: `boolean` 以外の整数列。`deploy_key` は対象外（既に BIGINT）。`is_` で始まる整数列は無い（確認済み）。
- **Laravel 標準のテーブルは対象外**（`api/database/migrations/{master,system}/0001_01_01_000001_create_laravel_tables.php`）。
- **まだリリースしていない**ため、既存のマイグレーションを直接書き換えてよい。デプロイ済みの環境への影響（ALTER のロック・ダウンタイム・行数の見積もり）は考慮しない。

## 対象（2026-12-28 時点、main で数えた値。Laravel 標準を除く）

| 項目 | 数 |
| --- | --- |
| 整数型の列の定義 | 202（181 種類） |
| 内訳（対象の定義） | `unsignedInteger` 153・`integer` 33・`unsignedTinyInteger` 11・`unsignedSmallInteger` 3・`smallInteger` 2（合計 202） |
| 除外 | `boolean` 75 列（規約どおり TinyInt のまま）・`deploy_key`（対象外）・Laravel 標準の 24 定義 |

`unsignedTinyInteger` の 11 列（`rarity`・`bonus_rarity`・`vip_level`・`before_vip_level`・`after_vip_level`・`node_no`・`attempts`（tool のみ））は、`boolean` ではないので BigInt にする（Q13 の線引き。ENUM は対象外）。

## 方針

1. **既存のマイグレーションを直接書き換える**（リリース前のため）。新しい migration を足さない。
2. **場所ごとに PR を分ける。** 1 PR は 1 つのパッケージ（または `api/` の 1 グループ）。
3. **Model・テスト・API の型を同じ PR で揃える。** 列の型が変わると、Model の cast・テストのフィクスチャ・API の JSON の型が変わる。
4. **検査**: Architecture テスト `IntegerColumnBigIntTest`（PR #266）で、新しい整数系の列の定義を検出する。既存の違反は許可リストに積み、移行の PR で 1 行ずつ消す（消し忘れも失敗にする）。

## 影響の確認（結果）

- **TiDB の UUID 変換**: 影響しない。`convert_trx_ids_to_uuid` は、列名の規約（`id` と、参照先のテーブル名 + `_id`）で対象を割り出す。対象の 202 列に、この名前の列は無い（名前の一覧で確認）。既存のマイグレーションを直接書き換えるため、変換のマイグレーション（`2026_01_01_999999`）との実行順の問題も無い。
- **Model の cast**: 既存の BIGINT 列（`deploy_key`）は、Model で `'integer'` に cast している（例: `MstEquipment`・`MstConfig`）。この経路で、BIGINT の値は PHP の整数として扱える前提で動いている。cast の無い列を含め、PHP の型（文字列か整数か）は、ローカルの環境（PHP 8.4、依存なし）では確かめられなかった。CI で、列の型を確かめるテストを足す。
- **クライアントの JSON**: API の整数は JSON の数値で返る。GDScript の `float` 経由では 2^53 を超える値が丸められる。実際の値の範囲を、列ごとに確かめる（未確認）。
- **配信の SQLite**: 整数系は INTEGER に写るため、型の変更は不要の見込み（未確認）。

## 確認の結果（2026-12-29）

- **クライアントの JSON（応答）**: サーバーのコードに、2^53（約 9.0×10^15）を超える値を応答に出す箇所は無い。`ChatRoomMemberLimit::GUILD`（`PHP_INT_MAX`）はテストでしか参照されず、応答に出ない。クライアントの `JSON.parse_string` は数値を `float` で読むため、2^53 を超える値は丸められる。現時点では、応答の値はこの範囲に入らない。マスターの値は管理ツールの入力で、コードでは上限を強制していないため、実データは未確認。
- **配信の SQLite**: エクスポートの型対応（`bigint`・`integer` 等）は、いずれも `INTEGER` に写り、書き出される DDL は移行前と同じ。クライアント（Godot 4.7.2・同梱の SQLite アドオン）で、`INTEGER` を読み直した結果は `int`（型 2）で、2^53 + 1 や 64 ビットの上下限まで元の値と一致した。`MasterRowReader.get_int` も、その値を精度を落とさずに返す。実際のエクスポートスクリプトの実行は未確認（MySQL と依存が必要）。
- **PHP の型**: CI のテスト（PHPUnit・`CastsMatchSchemaTest`）は、移行後の main で通っている。

## 残りの未確認

- マスターの実データ（管理ツールの入力）に、2^53 を超える値が入るか。
- エクスポートスクリプトの実行（docker を使う CI などで確かめる）。

## 作業の順（案）

1. 規約の追記（済み）。
2. Architecture テスト（PR #266）。
3. パッケージごとの移行 PR（既存のマイグレーションを直接書き換える。Model・テスト・API の型を同時に揃える）。
4. trx・log（シャード）の移行 PR（TiDB の変換との順序の問題は無い）。
5. クライアントの確認（JSON の値の範囲）。

## 完了の条件

- 対象の 202 列が、すべて BigInt になっている。
- Architecture テストの許可リストが空になっている。
- 既存のテスト（PHPUnit）と、API の確認が通る。
